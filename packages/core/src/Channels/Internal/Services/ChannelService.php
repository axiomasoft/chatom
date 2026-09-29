<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Internal\Services\ActorRefs;
use Chatom\Audit\Audits;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Authorization\Internal\Policies\SpacePolicyResolver;
use Chatom\Authorization\Policies\ChannelPolicy;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Events\ChannelArchived;
use Chatom\Channels\Events\ChannelCreated;
use Chatom\Channels\Events\ChannelUpdated;
use Chatom\Channels\Exceptions\ChannelTransitionException;
use Chatom\Channels\Exceptions\DirectChannelsUnsupportedException;
use Chatom\Channels\Exceptions\InvalidChannelTypeException;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Internal\Data\ChannelTransitionResult;
use Chatom\Channels\Internal\Data\CreateChannelInput;
use Chatom\Channels\Internal\Data\QueryChannelsInput;
use Chatom\Channels\Internal\Enums\ChannelTransitionCode;
use Chatom\Channels\Internal\Views\ChannelViewMapper;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Events\MemberAdded;
use Chatom\Members\Events\MemberRemoved;
use Chatom\Members\Events\MemberRoleChanged;
use Chatom\Members\Exceptions\MembershipTransitionException;
use Chatom\Members\Internal\Data\MembershipTransitionResult;
use Chatom\Members\Internal\Enums\MembershipTransitionCode;
use Chatom\Members\Internal\Views\MemberViewMapper;
use Chatom\Members\Models\ChannelMember;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Outbox\Internal\Data\OutboundIntent;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Closure;
use DateTimeInterface;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Ramsey\Uuid\Uuid;
use RuntimeException;

/**
 * The thin orchestration point for channel and membership lifecycle. All
 * persistence runs through the space-aware ChannelRepository (D3/D13); this
 * service only sequences the row work inside a transaction and dispatches the
 * domain events. No queries or where-chains live here — those are the
 * repository's job.
 *
 * Direct (1:1) channels are deterministic (D15): the channel id is a stable hash
 * of the sorted member pair, so direct() is an idempotent get-or-create and
 * there is exactly one canonical DM per pair. Direct channels are frozen (no
 * membership churn).
 */
final readonly class ChannelService
{
    /**
     * Namespace for the deterministic direct-channel UUIDv5 (D15). A fixed
     * namespace makes the hash stable across processes and deployments.
     */
    private const string DIRECT_NAMESPACE = '6f0f0b9a-7a4e-5d3c-9c2a-2b1f7e9d4c10';

    /**
     * The id-strategy keys for which deterministic direct-channel ids are valid
     * (D15): only the uuid family has a key column that can store a UUIDv5 hash.
     */
    private const array DIRECT_ID_STRATEGIES = ['uuid7'];

    public function __construct(
        private SpaceTransactions $transactions,
        private ChannelRepository $channels,
        private SpaceRegistry $spaces,
        private Dispatcher $events,
        private ChannelPolicy $channelPolicy,
        private SpacePolicyResolver $policies,
        private Audits $audits,
        private ActorDirectory $actors,
        private ScopeResolver $scopes,
        private ChannelViewMapper $channelViews,
        private MemberViewMapper $memberViews,
        private ActorRefs $actorRefs,
    ) {}

    /**
     * Create a channel and seat its initial roster (the creator as Owner, the
     * supplied memberIds as Members), then fire ChannelCreated and one MemberAdded
     * per seated member. Persistence is one transaction; the events fire AFTER it
     * commits (F10), so a failing listener can never roll back the channel.
     */
    public function create(CreateChannelInput $data): Channel
    {
        $this->assertChannelTypeAllowed($data->type, $data->space);

        /** @var array{0: Channel, 1: array<int, ChannelMember>} $result */
        $result = $this->transactions->run($this->spaces->get($data->space ?? 'default')->spaceId(), function () use ($data): array {
            $channel = $this->channels->create(
                attributes: [
                    'type' => $data->type,
                    'name' => $data->name,
                    'title' => $data->title,
                    'created_by' => $data->createdBy,
                    'settings' => $data->settings === [] ? null : $data->settings,
                    'extra_data' => $data->extraData === [] ? null : $data->extraData,
                ],
                space: $data->space,
            );

            $seated = [
                $this->seat(channel: $channel, userId: $data->createdBy, role: MemberRole::Owner, space: $data->space),
            ];

            foreach ($this->memberIdsExcept($data->memberIds, $data->createdBy) as $userId) {
                $seated[] = $this->seat(channel: $channel, userId: $userId, role: MemberRole::Member, space: $data->space);
            }

            $spaceModel = $this->spaces->get($data->space ?? 'default');
            OutboundIntent::stage(
                space: $spaceModel,
                event: OutboxEvent::ChannelCreated,
                eventId: 'channel.created:'.$channel->getKey(),
                payload: ['channel_id' => (string) $channel->getKey()],
                topic: (string) $channel->getKey(),
                resourceRevision: (int) $channel->revision,
            );

            foreach ($seated as $member) {
                OutboundIntent::stage(
                    space: $spaceModel,
                    event: OutboxEvent::MemberAdded,
                    eventId: 'member.added:'.$member->getKey(),
                    payload: [
                        'channel_id' => (string) $channel->getKey(),
                        'member_id' => (string) $member->getKey(),
                    ],
                    topic: (string) $channel->getKey(),
                    resourceRevision: (int) $member->revision,
                );
            }

            return [$channel, $seated];
        });

        [$channel, $seated] = $result;

        $this->events->dispatch(new ChannelCreated(space: SpaceId::from($this->scopes->spaceIdFromModel($channel)), channel: $this->channelViews->map($channel, $this->scopes->spaceFromModel($channel))));

        foreach ($seated as $member) {
            $this->events->dispatch(new MemberAdded(space: SpaceId::from($this->scopes->spaceIdFromModel($channel)), channel: ChannelId::from($channel->getKey()), member: $this->memberViews->map($member)));
        }

        return $channel;
    }

    /**
     * The canonical direct (1:1) channel for two actors, get-or-create. The id is
     * deterministic from the sorted member pair (D15), so concurrent or
     * repeated calls converge on one frozen channel. Both actors are seated.
     *
     * D15 constraint — uuid-only: the deterministic id is a UUIDv5 hash, which
     * needs a uuid key column. On a space whose id strategy is bigint or ulid this
     * is impossible (the hash would collide to id=0 or fail the ulid format), so
     * direct() fails fast with DirectChannelsUnsupportedException. The default
     * space is uuid7, so direct() works out of the box there.
     *
     * Persistence runs in one transaction; ChannelCreated and MemberAdded fire
     * AFTER it commits (F10) — a failing listener can never roll back the channel.
     *
     * @throws DirectChannelsUnsupportedException when the space is not uuid-keyed
     */
    public function direct(Actor $a, Actor $b, ?string $space = null): Channel
    {
        $this->assertSupportsDirectChannels($space);

        $channelId = $this->directChannelId(a: $a, b: $b);

        $existing = $this->channels->findDirectChannel(channelId: $channelId, space: $space);

        if ($existing instanceof Channel) {
            return $existing;
        }

        try {
            /** @var array{0: Channel, 1: array<int, ChannelMember>}|null $result */
            $result = $this->transactions->run($this->spaces->get($space ?? 'default')->spaceId(), function () use ($channelId, $a, $b, $space): ?array {
                $existing = $this->channels->findDirectChannel(channelId: $channelId, space: $space);

                if ($existing instanceof Channel) {
                    return null;
                }

                $channel = $this->channels->create(
                    attributes: [
                        'id' => $channelId,
                        'type' => 'direct',
                        'created_by' => $a->getChatomId(),
                        'frozen' => true,
                    ],
                    space: $space,
                );

                $seated = [
                    $this->seat(channel: $channel, userId: $a->getChatomId(), role: MemberRole::Member, space: $space),
                    $this->seat(channel: $channel, userId: $b->getChatomId(), role: MemberRole::Member, space: $space),
                ];

                return [$channel, $seated];
            });
        } catch (UniqueConstraintViolationException $exception) {
            // A concurrent creator may have committed the deterministic id while
            // this transaction waited on its unique key. Read only after rollback.
            $existing = $this->channels->findDirectChannel(channelId: $channelId, space: $space);

            if (! $existing instanceof Channel) {
                throw $exception;
            }

            return $existing;
        }

        // Another writer won the race inside the transaction: return the existing
        // channel without re-firing creation events.
        if ($result === null) {
            return $this->channels->findDirectChannel(channelId: $channelId, space: $space)
                ?? throw new RuntimeException("Direct channel [{$channelId}] vanished after creation.");
        }

        [$channel, $seated] = $result;

        $this->events->dispatch(new ChannelCreated(space: SpaceId::from($this->scopes->spaceIdFromModel($channel)), channel: $this->channelViews->map($channel, $this->scopes->spaceFromModel($channel))));

        foreach ($seated as $member) {
            $this->events->dispatch(new MemberAdded(space: SpaceId::from($this->scopes->spaceIdFromModel($channel)), channel: ChannelId::from($channel->getKey()), member: $this->memberViews->map($member)));
        }

        return $channel;
    }

    /**
     * A channel by key within a space, or null when absent.
     */
    public function find(string $id, ?string $space = null): ?Channel
    {
        return $this->channels->find(id: $id, space: $space);
    }

    /**
     * Cursor-paginated channels the actor belongs to (cursor-only, ADR-003),
     * newest-activity first and space-aware.
     *
     * @return CursorPaginator<int, Channel>
     */
    public function query(Actor $actor, QueryChannelsInput $criteria): CursorPaginator
    {
        return $this->channels->paginateForUser(
            userId: $actor->getChatomId(),
            type: $criteria->type,
            includeArchived: $criteria->includeArchived,
            cursor: $criteria->cursor,
            limit: $criteria->limit,
            space: $criteria->space,
        );
    }

    /**
     * Apply a partial update to a channel's mutable attributes and fire
     * ChannelUpdated.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function update(Channel $channel, array $attributes, Actor $actor, int $expectedRevision): Channel
    {
        $result = $this->channelMutation(
            channel: $channel,
            actor: $actor,
            expectedRevision: $expectedRevision,
            operation: 'update',
            attributes: $attributes,
        );
        $channel = $this->finishChannelMutation($channel, $result);

        if ($result->code === ChannelTransitionCode::Created) {
            $this->events->dispatch(new ChannelUpdated(space: SpaceId::from($this->scopes->spaceIdFromModel($channel)), channel: $this->channelViews->map($channel, $this->scopes->spaceFromModel($channel))));
        }

        return $channel;
    }

    /**
     * Add (or reactivate) an actor as a member and fire MemberAdded after the row
     * is persisted.
     */
    public function addMember(
        Channel $channel,
        Actor $actor,
        MemberRole $role = MemberRole::Member,
        ?Actor $caller = null,
    ): ChannelMember {
        $space = $this->spaceOf($channel);
        $caller ??= $actor;
        $channelId = (string) $channel->getKey();
        $userId = $actor->getChatomId();

        $result = $this->transactions->run($this->space($space)->spaceId(), function () use ($channelId, $userId, $role, $space, $caller, $actor): MembershipTransitionResult {
            $context = $this->channels->lockMembershipTransition(
                channelId: $channelId,
                userId: $userId,
                space: $space,
            );

            if (! $this->channelPolicy->addMember(caller: $caller, channel: $context->channel, target: $actor)) {
                return MembershipTransitionResult::rejected(MembershipTransitionCode::Unauthorized);
            }

            return $this->stageMembership(
                space: $this->space($space),
                channelId: $channelId,
                result: $this->channels->transitionMembershipAdd(context: $context, role: $role),
                event: OutboxEvent::MemberAdded,
                eventId: 'member.added:'.$channelId.':'.$userId,
            );
        });

        return $this->finishMembershipMutation(
            channel: $channel,
            result: $result,
            onCreated: function (MembershipTransitionResult $result) use ($channel): void {
                $this->events->dispatch(new MemberAdded(space: SpaceId::from($this->scopes->spaceIdFromModel($channel)), channel: ChannelId::from($channel->getKey()), member: $this->memberViews->map($result->member)));
            },
        );
    }

    /**
     * Soft-remove an actor's membership (left_at) and fire MemberRemoved.
     */
    public function removeMember(Channel $channel, Actor $actor, ?Actor $caller = null): void
    {
        $space = $this->spaceOf($channel);
        $caller ??= $actor;
        $channelId = (string) $channel->getKey();
        $userId = $actor->getChatomId();

        $result = $this->transactions->run($this->space($space)->spaceId(), function () use ($channelId, $userId, $space, $caller, $actor): MembershipTransitionResult {
            $context = $this->channels->lockMembershipTransition(
                channelId: $channelId,
                userId: $userId,
                space: $space,
            );

            if (! $this->channelPolicy->removeMember(caller: $caller, channel: $context->channel, target: $actor)) {
                return MembershipTransitionResult::rejected(MembershipTransitionCode::Unauthorized);
            }

            return $this->stageMembership(
                space: $this->space($space),
                channelId: $channelId,
                result: $this->channels->transitionMembershipRemove(context: $context),
                event: OutboxEvent::MemberRemoved,
                eventId: 'member.removed:'.$channelId.':'.$userId,
            );
        });

        $this->audits->record(
            action: AuditAction::Remove,
            actor: $this->actors->refOf($caller),
            target: [
                'channel_id' => $channelId,
                'member_id' => $userId,
                'action' => 'remove',
            ],
            outcome: $result->code->value,
        );

        $this->finishMembershipMutation(
            channel: $channel,
            result: $result,
            onCreated: function (MembershipTransitionResult $result) use ($channel, $userId): void {
                $this->events->dispatch(new MemberRemoved(space: SpaceId::from($this->scopes->spaceIdFromModel($channel)), channel: ChannelId::from($channel->getKey()), member: $this->actorRefs->fromStoredId($userId)));
            },
        );
    }

    /**
     * Change an actor's role in a channel and fire MemberRoleChanged with the
     * previous role.
     */
    public function updateRole(
        Channel $channel,
        Actor $actor,
        MemberRole $role,
        ?int $expectedRevision = null,
        ?Actor $caller = null,
    ): ChannelMember {
        $space = $this->spaceOf($channel);
        $caller ??= $actor;
        $channelId = (string) $channel->getKey();
        $userId = $actor->getChatomId();

        $result = $this->transactions->run($this->space($space)->spaceId(), function () use ($channelId, $userId, $role, $expectedRevision, $space, $caller, $actor): MembershipTransitionResult {
            $context = $this->channels->lockMembershipTransition(
                channelId: $channelId,
                userId: $userId,
                space: $space,
            );

            if (! $this->channelPolicy->changeMemberRole(caller: $caller, channel: $context->channel, target: $actor)) {
                return MembershipTransitionResult::rejected(MembershipTransitionCode::Unauthorized);
            }

            if ($expectedRevision === null) {
                return MembershipTransitionResult::rejected(MembershipTransitionCode::InvalidIntent);
            }

            return $this->stageMembership(
                space: $this->space($space),
                channelId: $channelId,
                result: $this->channels->transitionMembershipRole(
                    context: $context,
                    role: $role,
                    expectedRevision: $expectedRevision,
                ),
                event: OutboxEvent::MemberRoleChanged,
                eventId: 'member.role_changed:'.$channelId.':'.$userId.':'.$expectedRevision,
            );
        });

        $this->audits->record(
            action: AuditAction::Role,
            actor: $this->actors->refOf($caller),
            target: [
                'channel_id' => $channelId,
                'member_id' => $userId,
                'role' => $role->value,
                'previous_role' => $result->previousRole instanceof MemberRole
                    ? $result->previousRole->value
                    : '',
            ],
            outcome: $result->code->value,
        );

        return $this->finishMembershipMutation(
            channel: $channel,
            result: $result,
            onCreated: function (MembershipTransitionResult $result) use ($channel): void {
                $this->events->dispatch(new MemberRoleChanged(
                    space: SpaceId::from($this->scopes->spaceIdFromModel($channel)),
                    channel: ChannelId::from($channel->getKey()),
                    member: $this->memberViews->map($result->member),
                    previousRole: $result->previousRole ?? MemberRole::Member,
                ));
            },
        );
    }

    /**
     * Mute an actor in a channel until the given time (null = indefinitely).
     */
    public function mute(
        Channel $channel,
        Actor $actor,
        ?DateTimeInterface $until = null,
        ?Actor $caller = null,
    ): ChannelMember {
        $space = $this->spaceOf($channel);
        $caller ??= $actor;
        $channelId = (string) $channel->getKey();
        $userId = $actor->getChatomId();

        $result = $this->transactions->run($this->space($space)->spaceId(), function () use ($channelId, $userId, $until, $space, $caller, $actor): MembershipTransitionResult {
            $context = $this->channels->lockMembershipTransition(
                channelId: $channelId,
                userId: $userId,
                space: $space,
            );

            if (! $this->channelPolicy->muteMember(caller: $caller, channel: $context->channel, target: $actor)) {
                return MembershipTransitionResult::rejected(MembershipTransitionCode::Unauthorized);
            }

            return $this->channels->transitionMembershipMute(context: $context, until: $until);
        });

        return $this->finishMembershipMutation(
            channel: $channel,
            result: $result,
            onCreated: static function (): void {},
        );
    }

    /**
     * Clear an actor's mute in a channel.
     */
    public function unmute(Channel $channel, Actor $actor, ?Actor $caller = null): ChannelMember
    {
        return $this->mute(channel: $channel, actor: $actor, caller: $caller);
    }

    /**
     * Archive a channel (soft, via archived_at) and fire ChannelArchived.
     */
    public function archive(Channel $channel, Actor $actor, int $expectedRevision): Channel
    {
        $result = $this->channelMutation($channel, $actor, $expectedRevision, 'archive');
        $channel = $this->finishChannelMutation($channel, $result);

        if ($result->code === ChannelTransitionCode::Created) {
            $this->events->dispatch(new ChannelArchived(space: SpaceId::from($this->scopes->spaceIdFromModel($channel)), channel: $this->channelViews->map($channel, $this->scopes->spaceFromModel($channel)), archived: true));
        }

        return $channel;
    }

    /**
     * Unarchive a channel (clears archived_at) and fire ChannelArchived(false).
     */
    public function unarchive(Channel $channel, Actor $actor, int $expectedRevision): Channel
    {
        $result = $this->channelMutation($channel, $actor, $expectedRevision, 'unarchive');
        $channel = $this->finishChannelMutation($channel, $result);

        if ($result->code === ChannelTransitionCode::Created) {
            $this->events->dispatch(new ChannelArchived(space: SpaceId::from($this->scopes->spaceIdFromModel($channel)), channel: $this->channelViews->map($channel, $this->scopes->spaceFromModel($channel)), archived: false));
        }

        return $channel;
    }

    /**
     * Soft-delete a channel.
     */
    public function delete(Channel $channel, Actor $actor, int $expectedRevision): void
    {
        $result = $this->channelMutation($channel, $actor, $expectedRevision, 'delete');
        $this->audits->record(
            action: AuditAction::Remove,
            actor: $this->actors->refOf($actor),
            target: [
                'channel_id' => (string) $channel->getKey(),
                'action' => 'delete',
            ],
            outcome: $result->code->value,
        );
        $deleted = $this->finishChannelMutation($channel, $result);
        $channel->setRawAttributes($deleted->getAttributes(), true);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function channelMutation(
        Channel $channel,
        Actor $actor,
        int $expectedRevision,
        string $operation,
        array $attributes = [],
    ): ChannelTransitionResult {
        $space = $this->space($this->spaceOf($channel));
        $channelId = (string) $channel->getKey();

        return $this->transactions->run($space->spaceId(), function () use ($space, $channelId, $actor, $expectedRevision, $operation, $attributes): ChannelTransitionResult {
            $locked = $this->channels->lockChannelTransition(channelId: $channelId, space: $space->getId());
            $policy = $this->policies->forChannel($locked);
            $allowed = $operation === 'update'
                ? $policy->update($actor, $locked)
                : $policy->delete($actor, $locked);

            if (! $allowed) {
                throw ActionNotAllowedException::forMessage("Actor may not {$operation} channel [{$channelId}].");
            }

            if ($operation === 'delete') {
                $deleted = $this->channels->transitionChannelDelete($locked, $expectedRevision);

                if ($deleted->code === ChannelTransitionCode::Created) {
                    OutboundIntent::stage(
                        space: $space,
                        event: OutboxEvent::ChannelArchived,
                        eventId: 'channel.archived:'.$channelId.':'.$expectedRevision,
                        payload: ['channel_id' => $channelId, 'archived' => true],
                        topic: $channelId,
                        resourceRevision: $expectedRevision + 1,
                    );
                }

                return $deleted;
            }

            if ($operation === 'archive' && $locked->archived_at === null) {
                $attributes = ['archived_at' => now()];
            } elseif ($operation === 'unarchive') {
                $attributes = ['archived_at' => null];
            } elseif ($operation === 'archive') {
                $attributes = [];
            }

            $updated = $this->channels->transitionChannelUpdate($locked, $attributes, $expectedRevision);

            if ($updated->code === ChannelTransitionCode::Created) {
                $event = $operation === 'update' ? OutboxEvent::ChannelUpdated : OutboxEvent::ChannelArchived;
                OutboundIntent::stage(
                    space: $space,
                    event: $event,
                    eventId: $event->value.':'.$channelId.':'.$expectedRevision,
                    payload: ['channel_id' => $channelId],
                    topic: $channelId,
                    resourceRevision: $expectedRevision + 1,
                );
            }

            return $updated;
        });
    }

    private function stageMembership(
        Space $space,
        string $channelId,
        MembershipTransitionResult $result,
        OutboxEvent $event,
        string $eventId,
    ): MembershipTransitionResult {
        if ($result->code === MembershipTransitionCode::Created) {
            OutboundIntent::stage(
                space: $space,
                event: $event,
                eventId: $eventId,
                payload: ['channel_id' => $channelId],
                topic: $channelId,
                resourceRevision: $result->member instanceof ChannelMember ? (int) $result->member->revision : null,
            );
        }

        return $result;
    }

    private function finishChannelMutation(Channel $channel, ChannelTransitionResult $result): Channel
    {
        if ($result->code === ChannelTransitionCode::StaleRevision || $result->code === ChannelTransitionCode::InvalidIntent) {
            throw ChannelTransitionException::fromOutcome(
                outcome: $result->code->value,
                message: "Channel [{$channel->getKey()}] transition was rejected [{$result->code->value}].",
            );
        }

        return $result->channel ?? throw new RuntimeException("Channel [{$channel->getKey()}] transition finished without a row.");
    }

    /**
     * Persist one membership (persist-only, no events). Shared by create/direct/
     * addMember so the seat step lives in exactly one place; the caller decides
     * when to fire MemberAdded so creation events can be deferred until after the
     * transaction commits (F10).
     */
    private function seat(Channel $channel, string|int $userId, MemberRole $role, ?string $space): ChannelMember
    {
        $channelId = (string) $channel->getKey();
        $context = $this->channels->lockMembershipTransition(
            channelId: $channelId,
            userId: $userId,
            space: $space,
        );
        $result = $this->channels->transitionMembershipAdd(context: $context, role: $role, bootstrap: true);

        if (! $result->member instanceof ChannelMember) {
            throw new RuntimeException(
                "Unable to seat [{$userId}] on channel [{$channelId}]: {$result->code->value}.",
            );
        }

        return $result->member;
    }

    /**
     * @param  Closure(MembershipTransitionResult):void  $onCreated
     */
    private function finishMembershipMutation(
        Channel $channel,
        MembershipTransitionResult $result,
        Closure $onCreated,
    ): ChannelMember {
        if ($result->code === MembershipTransitionCode::Unauthorized) {
            throw ActionNotAllowedException::forMessage(
                "Actor may not change membership on channel [{$channel->getKey()}].",
            );
        }

        if (in_array($result->code, [MembershipTransitionCode::InvalidIntent, MembershipTransitionCode::Frozen, MembershipTransitionCode::StaleRevision], true)) {
            throw MembershipTransitionException::fromOutcome(
                outcome: $result->code->value,
                message: "Membership transition on channel [{$channel->getKey()}] was rejected [{$result->code->value}].",
            );
        }

        if (! $result->member instanceof ChannelMember) {
            throw new RuntimeException(
                "Membership transition on channel [{$channel->getKey()}] finished without a member row.",
            );
        }

        if ($result->code === MembershipTransitionCode::Created) {
            $onCreated($result);
        }

        return $result->member;
    }

    private function space(?string $spaceId): Space
    {
        return $this->spaces->get($spaceId ?? 'default');
    }

    /**
     * Enforce the space's channel-type scope: when the space restricts the types
     * it accepts (allowedChannelTypes is not null), a create() of any other type
     * fails fast before the transaction opens. An unset scope (null) allows every
     * registered type, so behaviour is identical to before (space-override ??
     * global). This is an extra restriction on top of the channel-type existence
     * check; direct() bypasses it (the internal 'direct' type is a dedicated API).
     *
     * @throws InvalidChannelTypeException
     */
    private function assertChannelTypeAllowed(string $type, ?string $space): void
    {
        $resolved = $this->spaces->get($space ?? 'default');
        $allowed = $resolved->allowedChannelTypes();

        if ($allowed === null || in_array($type, $allowed, true)) {
            return;
        }

        throw InvalidChannelTypeException::forMessage(
            "Channel type [{$type}] is not allowed on space [{$resolved->getId()}].",
        );
    }

    /**
     * Guard the D15 uuid-only constraint: a deterministic DM id is a UUIDv5 hash,
     * so the target space must use a uuid id strategy. A bigint or ulid key cannot
     * hold the hash, so we fail fast before touching the database.
     *
     * @throws DirectChannelsUnsupportedException
     */
    private function assertSupportsDirectChannels(?string $space): void
    {
        $resolved = $this->spaces->get($space ?? 'default');
        $strategy = $resolved->idStrategyKey();

        if (in_array($strategy, self::DIRECT_ID_STRATEGIES, true)) {
            return;
        }

        throw DirectChannelsUnsupportedException::forSpace(space: $resolved->getId(), strategy: $strategy);
    }

    /**
     * The deterministic direct-channel id for a pair (D15): a UUIDv5 over the
     * sorted set of the two member ids under a fixed namespace. Stable across
     * processes, order-independent, and a valid uuid-strategy key. The hash maps
     * the unordered pair to one canonical channel.
     */
    private function directChannelId(Actor $a, Actor $b): string
    {
        $ids = [(string) $a->getChatomId(), (string) $b->getChatomId()];

        sort($ids);

        return Uuid::uuid5(self::DIRECT_NAMESPACE, implode(':', $ids))->toString();
    }

    /**
     * The member ids to seat besides the creator (deduplicated, creator
     * excluded so they are not seated twice).
     *
     * @param  array<int, string|int>  $memberIds
     * @return array<int, string|int>
     */
    private function memberIdsExcept(array $memberIds, string|int $createdBy): array
    {
        return collect($memberIds)
            ->reject(fn (string|int $id): bool => (string) $id === (string) $createdBy)
            ->unique(fn (string|int $id): string => (string) $id)
            ->values()
            ->all();
    }

    /**
     * The space a channel lives on, read from its discriminator column (null for
     * the default space, matching the repository's null-resolves-default rule).
     */
    private function spaceOf(Channel $channel): ?string
    {
        $space = $channel->getAttribute('space');

        return is_string($space) ? $space : null;
    }
}
