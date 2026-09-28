<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Services;

use Chatom\Actors\ActorIdentity;
use Chatom\Actors\Contracts\Chatable;
use Chatom\Audit\Audits;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Authorization\Policies\ChannelPolicy;
use Chatom\Authorization\Policies\PanelPolicyResolver;
use Chatom\Channels\Contracts\ChannelRepository;
use Chatom\Channels\Data\ChannelTransitionResult;
use Chatom\Channels\Data\CreateChannelData;
use Chatom\Channels\Data\QueryChannelsData;
use Chatom\Channels\Enums\ChannelTransitionCode;
use Chatom\Channels\Events\ChannelArchived;
use Chatom\Channels\Events\ChannelCreated;
use Chatom\Channels\Events\ChannelUpdated;
use Chatom\Channels\Exceptions\ChannelTransitionException;
use Chatom\Channels\Exceptions\DirectChannelsUnsupportedException;
use Chatom\Channels\Exceptions\InvalidChannelTypeException;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Data\MembershipTransitionResult;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Enums\MembershipTransitionCode;
use Chatom\Members\Events\MemberAdded;
use Chatom\Members\Events\MemberRemoved;
use Chatom\Members\Events\MemberRoleChanged;
use Chatom\Members\Exceptions\MembershipTransitionException;
use Chatom\Members\Models\ChannelMember;
use Chatom\Outbox\Data\OutboundIntent;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Spaces\Panel;
use Chatom\Spaces\PanelRegistry;
use Chatom\Spaces\PanelTransaction;
use Closure;
use DateTimeInterface;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Ramsey\Uuid\Uuid;
use RuntimeException;

/**
 * The thin orchestration point for channel and membership lifecycle. All
 * persistence runs through the panel-aware ChannelRepository (D3/D13); this
 * service only sequences the row work inside a transaction and dispatches the
 * domain events. No queries or where-chains live here — those are the
 * repository's job.
 *
 * Direct (1:1) channels are deterministic (D15): the channel id is a stable hash
 * of the sorted participant pair, so direct() is an idempotent get-or-create and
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
        private ChannelRepository $channels,
        private PanelRegistry $panels,
        private Dispatcher $events,
        private ChannelPolicy $channelPolicy,
        private PanelPolicyResolver $policies,
        private Audits $audits,
    ) {}

    /**
     * Create a channel and seat its initial roster (the creator as Owner, the
     * supplied memberIds as Members), then fire ChannelCreated and one MemberAdded
     * per seated member. Persistence is one transaction; the events fire AFTER it
     * commits (F10), so a failing listener can never roll back the channel.
     */
    public function create(CreateChannelData $data): Channel
    {
        $this->assertChannelTypeAllowed($data->type, $data->panel);

        /** @var array{0: Channel, 1: array<int, ChannelMember>} $result */
        $result = PanelTransaction::run($this->panels->get($data->panel ?? 'default'), function () use ($data): array {
            $channel = $this->channels->create(
                attributes: [
                    'type' => $data->type,
                    'name' => $data->name,
                    'title' => $data->title,
                    'created_by' => $data->createdBy,
                    'settings' => $data->settings === [] ? null : $data->settings,
                    'extra_data' => $data->extraData === [] ? null : $data->extraData,
                ],
                panel: $data->panel,
            );

            $seated = [
                $this->seat(channel: $channel, userId: $data->createdBy, role: MemberRole::Owner, panel: $data->panel),
            ];

            foreach ($this->memberIdsExcept($data->memberIds, $data->createdBy) as $userId) {
                $seated[] = $this->seat(channel: $channel, userId: $userId, role: MemberRole::Member, panel: $data->panel);
            }

            $panelModel = $this->panels->get($data->panel ?? 'default');
            OutboundIntent::stage(
                panel: $panelModel,
                event: OutboxEvent::ChannelCreated,
                eventId: 'channel.created:'.$channel->getKey(),
                payload: ['channel_id' => (string) $channel->getKey()],
                topic: (string) $channel->getKey(),
                resourceRevision: (int) $channel->revision,
            );

            foreach ($seated as $member) {
                OutboundIntent::stage(
                    panel: $panelModel,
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

        $this->events->dispatch(new ChannelCreated(channel: $channel));

        foreach ($seated as $member) {
            $this->events->dispatch(new MemberAdded(channel: $channel, member: $member));
        }

        return $channel;
    }

    /**
     * The canonical direct (1:1) channel for two actors, get-or-create. The id is
     * deterministic from the sorted participant pair (D15), so concurrent or
     * repeated calls converge on one frozen channel. Both actors are seated.
     *
     * D15 constraint — uuid-only: the deterministic id is a UUIDv5 hash, which
     * needs a uuid key column. On a panel whose id strategy is bigint or ulid this
     * is impossible (the hash would collide to id=0 or fail the ulid format), so
     * direct() fails fast with DirectChannelsUnsupportedException. The default
     * panel is uuid7, so direct() works out of the box there.
     *
     * Persistence runs in one transaction; ChannelCreated and MemberAdded fire
     * AFTER it commits (F10) — a failing listener can never roll back the channel.
     *
     * @throws DirectChannelsUnsupportedException when the panel is not uuid-keyed
     */
    public function direct(Chatable $a, Chatable $b, ?string $panel = null): Channel
    {
        $this->assertSupportsDirectChannels($panel);

        $channelId = $this->directChannelId(a: $a, b: $b);

        $existing = $this->channels->findDirectChannel(channelId: $channelId, panel: $panel);

        if ($existing instanceof Channel) {
            return $existing;
        }

        try {
            /** @var array{0: Channel, 1: array<int, ChannelMember>}|null $result */
            $result = PanelTransaction::run($this->panels->get($panel ?? 'default'), function () use ($channelId, $a, $b, $panel): ?array {
                $existing = $this->channels->findDirectChannel(channelId: $channelId, panel: $panel);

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
                    panel: $panel,
                );

                $seated = [
                    $this->seat(channel: $channel, userId: $a->getChatomId(), role: MemberRole::Member, panel: $panel),
                    $this->seat(channel: $channel, userId: $b->getChatomId(), role: MemberRole::Member, panel: $panel),
                ];

                return [$channel, $seated];
            });
        } catch (UniqueConstraintViolationException $exception) {
            // A concurrent creator may have committed the deterministic id while
            // this transaction waited on its unique key. Read only after rollback.
            $existing = $this->channels->findDirectChannel(channelId: $channelId, panel: $panel);

            if (! $existing instanceof Channel) {
                throw $exception;
            }

            return $existing;
        }

        // Another writer won the race inside the transaction: return the existing
        // channel without re-firing creation events.
        if ($result === null) {
            return $this->channels->findDirectChannel(channelId: $channelId, panel: $panel)
                ?? throw new RuntimeException("Direct channel [{$channelId}] vanished after creation.");
        }

        [$channel, $seated] = $result;

        $this->events->dispatch(new ChannelCreated(channel: $channel));

        foreach ($seated as $member) {
            $this->events->dispatch(new MemberAdded(channel: $channel, member: $member));
        }

        return $channel;
    }

    /**
     * A channel by key within a panel, or null when absent.
     */
    public function find(string $id, ?string $panel = null): ?Channel
    {
        return $this->channels->find(id: $id, panel: $panel);
    }

    /**
     * Cursor-paginated channels the actor belongs to (cursor-only, ADR-003),
     * newest-activity first and panel-aware.
     *
     * @return CursorPaginator<int, Channel>
     */
    public function query(Chatable $actor, QueryChannelsData $criteria): CursorPaginator
    {
        return $this->channels->paginateForUser(
            userId: $actor->getChatomId(),
            type: $criteria->type,
            includeArchived: $criteria->includeArchived,
            cursor: $criteria->cursor,
            limit: $criteria->limit,
            panel: $criteria->panel,
        );
    }

    /**
     * Apply a partial update to a channel's mutable attributes and fire
     * ChannelUpdated.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function update(Channel $channel, array $attributes, Chatable $actor, int $expectedRevision): Channel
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
            $this->events->dispatch(new ChannelUpdated(channel: $channel));
        }

        return $channel;
    }

    /**
     * Add (or reactivate) an actor as a member and fire MemberAdded after the row
     * is persisted.
     */
    public function addMember(
        Channel $channel,
        Chatable $actor,
        MemberRole $role = MemberRole::Member,
        ?Chatable $caller = null,
    ): ChannelMember {
        $panel = $this->panelOf($channel);
        $caller ??= $actor;
        $channelId = (string) $channel->getKey();
        $userId = $actor->getChatomId();

        $result = PanelTransaction::run($this->panel($panel), function () use ($channelId, $userId, $role, $panel, $caller, $actor): MembershipTransitionResult {
            $context = $this->channels->lockMembershipTransition(
                channelId: $channelId,
                userId: $userId,
                panel: $panel,
            );

            if (! $this->channelPolicy->addMember(caller: $caller, channel: $context->channel, target: $actor)) {
                return MembershipTransitionResult::rejected(MembershipTransitionCode::Unauthorized);
            }

            return $this->stageMembership(
                panel: $this->panel($panel),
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
                $this->events->dispatch(new MemberAdded(channel: $channel, member: $result->member));
            },
        );
    }

    /**
     * Soft-remove an actor's membership (left_at) and fire MemberRemoved.
     */
    public function removeMember(Channel $channel, Chatable $actor, ?Chatable $caller = null): void
    {
        $panel = $this->panelOf($channel);
        $caller ??= $actor;
        $channelId = (string) $channel->getKey();
        $userId = $actor->getChatomId();

        $result = PanelTransaction::run($this->panel($panel), function () use ($channelId, $userId, $panel, $caller, $actor): MembershipTransitionResult {
            $context = $this->channels->lockMembershipTransition(
                channelId: $channelId,
                userId: $userId,
                panel: $panel,
            );

            if (! $this->channelPolicy->removeMember(caller: $caller, channel: $context->channel, target: $actor)) {
                return MembershipTransitionResult::rejected(MembershipTransitionCode::Unauthorized);
            }

            return $this->stageMembership(
                panel: $this->panel($panel),
                channelId: $channelId,
                result: $this->channels->transitionMembershipRemove(context: $context),
                event: OutboxEvent::MemberRemoved,
                eventId: 'member.removed:'.$channelId.':'.$userId,
            );
        });

        $this->audits->record(
            action: AuditAction::Remove,
            actor: ActorIdentity::from($caller),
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
                $this->events->dispatch(new MemberRemoved(channel: $channel, userId: $userId));
            },
        );
    }

    /**
     * Change an actor's role in a channel and fire MemberRoleChanged with the
     * previous role.
     */
    public function updateRole(
        Channel $channel,
        Chatable $actor,
        MemberRole $role,
        ?int $expectedRevision = null,
        ?Chatable $caller = null,
    ): ChannelMember {
        $panel = $this->panelOf($channel);
        $caller ??= $actor;
        $channelId = (string) $channel->getKey();
        $userId = $actor->getChatomId();

        $result = PanelTransaction::run($this->panel($panel), function () use ($channelId, $userId, $role, $expectedRevision, $panel, $caller, $actor): MembershipTransitionResult {
            $context = $this->channels->lockMembershipTransition(
                channelId: $channelId,
                userId: $userId,
                panel: $panel,
            );

            if (! $this->channelPolicy->changeMemberRole(caller: $caller, channel: $context->channel, target: $actor)) {
                return MembershipTransitionResult::rejected(MembershipTransitionCode::Unauthorized);
            }

            if ($expectedRevision === null) {
                return MembershipTransitionResult::rejected(MembershipTransitionCode::InvalidIntent);
            }

            return $this->stageMembership(
                panel: $this->panel($panel),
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
            actor: ActorIdentity::from($caller),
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
                    channel: $channel,
                    member: $result->member,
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
        Chatable $actor,
        ?DateTimeInterface $until = null,
        ?Chatable $caller = null,
    ): ChannelMember {
        $panel = $this->panelOf($channel);
        $caller ??= $actor;
        $channelId = (string) $channel->getKey();
        $userId = $actor->getChatomId();

        $result = PanelTransaction::run($this->panel($panel), function () use ($channelId, $userId, $until, $panel, $caller, $actor): MembershipTransitionResult {
            $context = $this->channels->lockMembershipTransition(
                channelId: $channelId,
                userId: $userId,
                panel: $panel,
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
    public function unmute(Channel $channel, Chatable $actor, ?Chatable $caller = null): ChannelMember
    {
        return $this->mute(channel: $channel, actor: $actor, caller: $caller);
    }

    /**
     * Archive a channel (soft, via archived_at) and fire ChannelArchived.
     */
    public function archive(Channel $channel, Chatable $actor, int $expectedRevision): Channel
    {
        $result = $this->channelMutation($channel, $actor, $expectedRevision, 'archive');
        $channel = $this->finishChannelMutation($channel, $result);

        if ($result->code === ChannelTransitionCode::Created) {
            $this->events->dispatch(new ChannelArchived(channel: $channel, archived: true));
        }

        return $channel;
    }

    /**
     * Unarchive a channel (clears archived_at) and fire ChannelArchived(false).
     */
    public function unarchive(Channel $channel, Chatable $actor, int $expectedRevision): Channel
    {
        $result = $this->channelMutation($channel, $actor, $expectedRevision, 'unarchive');
        $channel = $this->finishChannelMutation($channel, $result);

        if ($result->code === ChannelTransitionCode::Created) {
            $this->events->dispatch(new ChannelArchived(channel: $channel, archived: false));
        }

        return $channel;
    }

    /**
     * Soft-delete a channel.
     */
    public function delete(Channel $channel, Chatable $actor, int $expectedRevision): void
    {
        $result = $this->channelMutation($channel, $actor, $expectedRevision, 'delete');
        $this->audits->record(
            action: AuditAction::Remove,
            actor: ActorIdentity::from($actor),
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
        Chatable $actor,
        int $expectedRevision,
        string $operation,
        array $attributes = [],
    ): ChannelTransitionResult {
        $panel = $this->panel($this->panelOf($channel));
        $channelId = (string) $channel->getKey();

        return PanelTransaction::run($panel, function () use ($panel, $channelId, $actor, $expectedRevision, $operation, $attributes): ChannelTransitionResult {
            $locked = $this->channels->lockChannelTransition(channelId: $channelId, panel: $panel->getId());
            $policy = $this->policies->forChannel($locked);
            $allowed = $operation === 'update'
                ? $policy->update($actor, $locked)
                : $policy->delete($actor, $locked);

            if (! $allowed) {
                throw new ActionNotAllowedException("Actor may not {$operation} channel [{$channelId}].");
            }

            if ($operation === 'delete') {
                $deleted = $this->channels->transitionChannelDelete($locked, $expectedRevision);

                if ($deleted->code === ChannelTransitionCode::Created) {
                    OutboundIntent::stage(
                        panel: $panel,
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
                    panel: $panel,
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
        Panel $panel,
        string $channelId,
        MembershipTransitionResult $result,
        OutboxEvent $event,
        string $eventId,
    ): MembershipTransitionResult {
        if ($result->code === MembershipTransitionCode::Created) {
            OutboundIntent::stage(
                panel: $panel,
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
            throw new ChannelTransitionException(
                outcome: $result->code,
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
    private function seat(Channel $channel, string|int $userId, MemberRole $role, ?string $panel): ChannelMember
    {
        $channelId = (string) $channel->getKey();
        $context = $this->channels->lockMembershipTransition(
            channelId: $channelId,
            userId: $userId,
            panel: $panel,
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
            throw new ActionNotAllowedException(
                "Actor may not change membership on channel [{$channel->getKey()}].",
            );
        }

        if (in_array($result->code, [MembershipTransitionCode::InvalidIntent, MembershipTransitionCode::Frozen, MembershipTransitionCode::StaleRevision], true)) {
            throw new MembershipTransitionException(
                outcome: $result->code,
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

    private function panel(?string $panelId): Panel
    {
        return $this->panels->get($panelId ?? 'default');
    }

    /**
     * Enforce the panel's channel-type scope: when the panel restricts the types
     * it accepts (allowedChannelTypes is not null), a create() of any other type
     * fails fast before the transaction opens. An unset scope (null) allows every
     * registered type, so behaviour is identical to before (panel-override ??
     * global). This is an extra restriction on top of the channel-type existence
     * check; direct() bypasses it (the internal 'direct' type is a dedicated API).
     *
     * @throws InvalidChannelTypeException
     */
    private function assertChannelTypeAllowed(string $type, ?string $panel): void
    {
        $resolved = $this->panels->get($panel ?? 'default');
        $allowed = $resolved->allowedChannelTypes();

        if ($allowed === null || in_array($type, $allowed, true)) {
            return;
        }

        throw new InvalidChannelTypeException(
            "Channel type [{$type}] is not allowed on panel [{$resolved->getId()}].",
        );
    }

    /**
     * Guard the D15 uuid-only constraint: a deterministic DM id is a UUIDv5 hash,
     * so the target panel must use a uuid id strategy. A bigint or ulid key cannot
     * hold the hash, so we fail fast before touching the database.
     *
     * @throws DirectChannelsUnsupportedException
     */
    private function assertSupportsDirectChannels(?string $panel): void
    {
        $resolved = $this->panels->get($panel ?? 'default');
        $strategy = $resolved->idStrategyKey();

        if (in_array($strategy, self::DIRECT_ID_STRATEGIES, true)) {
            return;
        }

        throw DirectChannelsUnsupportedException::forPanel(panel: $resolved->getId(), strategy: $strategy);
    }

    /**
     * The deterministic direct-channel id for a pair (D15): a UUIDv5 over the
     * sorted set of the two participant ids under a fixed namespace. Stable across
     * processes, order-independent, and a valid uuid-strategy key. The hash maps
     * the unordered pair to one canonical channel.
     */
    private function directChannelId(Chatable $a, Chatable $b): string
    {
        $ids = [(string) $a->getChatomId(), (string) $b->getChatomId()];

        sort($ids);

        return Uuid::uuid5(self::DIRECT_NAMESPACE, implode(':', $ids))->toString();
    }

    /**
     * The participant ids to seat besides the creator (deduplicated, creator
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
     * The panel a channel lives on, read from its discriminator column (null for
     * the default panel, matching the repository's null-resolves-default rule).
     */
    private function panelOf(Channel $channel): ?string
    {
        $panel = $channel->getAttribute('panel');

        return is_string($panel) ? $panel : null;
    }
}
