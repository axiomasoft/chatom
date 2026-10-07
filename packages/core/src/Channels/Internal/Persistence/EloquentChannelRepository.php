<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Persistence;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Internal\Data\ChannelTransitionResult;
use Chatom\Channels\Internal\Enums\ChannelTransitionCode;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Data\PaginationLimits;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Exceptions\NotAMemberException;
use Chatom\Members\Internal\Data\MembershipTransitionContext;
use Chatom\Members\Internal\Data\MembershipTransitionResult;
use Chatom\Members\Internal\Enums\MembershipTransitionCode;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Internal\Enums\PositionSource;
use Chatom\Messages\Models\Message;
use Chatom\ReadState\Internal\Data\ReadWatermarkAdvanceResult;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Support\Internal\Values;
use DateTimeInterface;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;

/**
 * Eloquent-backed channel store/read plus the membership lookups the send
 * pipeline relies on (AuthorizeSender). Resolved space-aware (D3/D13): channel
 * and member model classes come from the space's model map. Opens no
 * transactions and dispatches no events.
 */
final readonly class EloquentChannelRepository implements ChannelRepository
{
    public function __construct(
        private SpaceTransactions $transactions,
        private PaginationLimits $pagination,
        private SpaceRegistry $spaces,
    ) {}

    public function create(array $attributes, ?string $space = null): Channel
    {
        $channel = $this->channel(space: $space);
        $channel->fill([...$attributes, 'revision' => 1]);

        // The list orders by (last_message_at desc, id desc) — both must be
        // non-null for cursor pagination to be stable on SQLite and PG. A fresh
        // channel has no messages yet, so seed last_message_at from the creation
        // time; the first message advances it. This keeps message-less channels
        // (e.g. direct rooms) addressable by the cursor.
        if ($channel->getAttribute('last_message_at') === null) {
            $channel->setAttribute('last_message_at', $channel->freshTimestamp());
        }

        $channel->save();

        return $channel;
    }

    public function update(Channel $channel, array $attributes): Channel
    {
        $channel->fill($attributes);
        $channel->save();

        return $channel;
    }

    public function delete(Channel $channel): void
    {
        $channel->delete();
    }

    public function lockChannelTransition(string $channelId, ?string $space = null): Channel
    {
        return $this->channel(space: $space)->newQuery()
            ->withTrashed()
            ->whereKey($channelId)
            ->lockForUpdate()
            ->first()
            ?? throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$channelId}].");
    }

    /** @param array<string, mixed> $attributes */
    public function transitionChannelUpdate(Channel $channel, array $attributes, int $expectedRevision): ChannelTransitionResult
    {
        if ($channel->trashed()) {
            return ChannelTransitionResult::rejected(ChannelTransitionCode::InvalidIntent);
        }

        if ($channel->revision !== $expectedRevision) {
            return ChannelTransitionResult::rejected(ChannelTransitionCode::StaleRevision);
        }

        $channel->fill($attributes);

        if (! $channel->isDirty()) {
            return ChannelTransitionResult::unchanged($channel);
        }

        $updated = $channel->newQuery()
            ->whereKey(Values::string($channel->getKey()))
            ->where('revision', $expectedRevision)
            ->whereNull('deleted_at')
            ->toBase()->update([
                ...$channel->getDirty(),
                'revision' => $expectedRevision + 1,
                'updated_at' => now(),
            ]);

        if ($updated !== 1) {
            return ChannelTransitionResult::rejected(ChannelTransitionCode::StaleRevision);
        }

        return ChannelTransitionResult::created($channel->fresh() ?? $channel);
    }

    public function transitionChannelDelete(Channel $channel, int $expectedRevision): ChannelTransitionResult
    {
        if ($channel->trashed()) {
            return ChannelTransitionResult::unchanged($channel);
        }

        if ($channel->revision !== $expectedRevision) {
            return ChannelTransitionResult::rejected(ChannelTransitionCode::StaleRevision);
        }

        $updated = $channel->newQuery()
            ->whereKey(Values::string($channel->getKey()))
            ->where('revision', $expectedRevision)
            ->whereNull('deleted_at')
            ->update([
                'deleted_at' => now(),
                'revision' => $expectedRevision + 1,
                'updated_at' => now(),
            ]);

        if ($updated !== 1) {
            return ChannelTransitionResult::rejected(ChannelTransitionCode::StaleRevision);
        }

        return ChannelTransitionResult::created($channel->newQuery()->withTrashed()->find(Values::string($channel->getKey())) ?? $channel);
    }

    public function find(string $id, ?string $space = null): ?Channel
    {
        return $this->channel(space: $space)->newQuery()->find($id);
    }

    public function findIncludingTrashed(string $id, ?string $space = null): ?Channel
    {
        return $this->channel(space: $space)->newQuery()->withTrashed()->find($id);
    }

    public function paginateForUser(
        ActorRef $userId,
        ?string $type = null,
        bool $includeArchived = false,
        ?string $cursor = null,
        int $limit = 50,
        ?string $space = null,
    ): CursorPaginator {
        $limit = min($limit, $this->pagination->maxLimit);

        $channel = $this->channel(space: $space);

        $query = $channel->newQuery();
        $this->restrictToMemberChannels(query: $query, userId: $userId, space: $space);
        $query
            ->when($type !== null, fn (Builder $q) => $q->where('type', $type))
            ->unless($includeArchived, fn (Builder $q) => $q->whereNull('archived_at'))
            ->latest('last_message_at')
            ->orderByDesc($channel->getKeyName());

        return $query->cursorPaginate(
            perPage: $limit,
            cursor: $cursor !== null ? Cursor::fromEncoded($cursor) : null,
        );
    }

    public function paginateMembers(
        string $channelId,
        ?string $cursor = null,
        int $limit = 50,
        ?string $space = null,
    ): CursorPaginator {
        $limit = min($limit, $this->pagination->maxLimit);
        $model = $this->member(space: $space);

        return $model->newQuery()
            ->where('channel_id', $channelId)
            ->whereNull('left_at')
            ->orderBy($model->getKeyName())
            ->cursorPaginate(
                perPage: $limit,
                cursor: $cursor !== null ? Cursor::fromEncoded($cursor) : null,
            );
    }

    public function totalUnreadForUser(ActorRef $userId, ?string $space = null): int
    {
        $member = $this->member(space: $space);
        $message = $this->message(space: $space);
        $membersTable = $member->getTable();
        $messagesTable = $message->getTable();

        $connection = $message->getConnection();
        // A correlated range count seeks from each membership's watermark. A join with an OR-null
        // predicate can scan the complete channel history before applying that watermark.
        $unread = $connection->table($messagesTable)
            ->whereColumn("{$messagesTable}.channel_id", "{$membersTable}.channel_id")
            ->where(fn (\Illuminate\Database\Query\Builder $query) => $query->where("{$messagesTable}.sender_type", '!=', $userId->type)->orWhere("{$messagesTable}.sender_id", '!=', $userId->id))
            ->where("{$messagesTable}.silent", false)
            ->whereNotIn("{$messagesTable}.status", [MessageStatus::Pending->value, MessageStatus::Hidden->value])
            ->where("{$messagesTable}.position_source", PositionSource::Commit->value)
            ->whereNull("{$messagesTable}.deleted_at")
            ->whereRaw(new UnreadRangeExpression($messagesTable, $membersTable))
            ->selectRaw('count(*)');
        $counts = $member->newQuery()
            ->where('user_type', $userId->type)->where('user_id', $userId->id)
            ->whereNull('left_at')
            ->selectSub($unread, 'unread');

        return (int) $connection->query()->fromSub($counts, 'member_unread')->sum('unread');
    }

    public function findDirectChannel(string $channelId, ?string $space = null): ?Channel
    {
        return $this->channel(space: $space)->newQuery()
            ->whereKey($channelId)
            ->where('type', 'direct')
            ->first();
    }

    public function getForUser(ActorRef $userId, ?string $space = null): Collection
    {
        $channel = $this->channel(space: $space);
        $query = $channel->newQuery();
        $this->restrictToMemberChannels(query: $query, userId: $userId, space: $space);

        return $query
            ->latest('last_message_at')
            ->get();
    }

    public function archive(Channel $channel): void
    {
        $channel->forceFill(['archived_at' => now()])->save();
    }

    public function memberOf(string $channelId, ActorRef $userId, ?string $space = null): ?ChannelMember
    {
        return $this->member(space: $space)->newQuery()
            ->where('channel_id', $channelId)
            ->where('user_type', $userId->type)->where('user_id', $userId->id)
            ->whereNull('left_at')
            ->first();
    }

    public function activeMembers(string $channelId, ?string $space = null): Collection
    {
        return $this->member(space: $space)->newQuery()
            ->where('channel_id', $channelId)
            ->whereNull('left_at')
            ->get();
    }

    public function membershipsOf(ActorRef $userId, ?string $space = null): Collection
    {
        return $this->member(space: $space)->newQuery()
            ->where('user_type', $userId->type)->where('user_id', $userId->id)
            ->whereNull('left_at')
            ->get();
    }

    public function markMemberRead(
        ChannelMember $member,
        string $lastReadMessageId,
        DateTimeInterface $readAt,
    ): ChannelMember {
        $member->forceFill([
            'last_read_message_id' => $lastReadMessageId,
            'last_read_at' => $readAt,
            'unread_count' => 0,
        ])->save();

        return $member;
    }

    public function lockMemberForReadMark(
        string $channelId,
        ActorRef $userId,
        ?string $space = null,
    ): ?ChannelMember {
        return $this->member(space: $space)->newQuery()
            ->where('channel_id', $channelId)
            ->where('user_type', $userId->type)->where('user_id', $userId->id)
            ->whereNull('left_at')
            ->lockForUpdate()
            ->first();
    }

    public function advanceReadWatermark(
        ChannelMember $member,
        int $targetPosition,
        string $lastReadMessageId,
        DateTimeInterface $readAt,
        ?string $space = null,
    ): ReadWatermarkAdvanceResult {
        $stored = $member->last_read_position;
        $storedPosition = $stored === null ? null : Values::integer($stored);

        if ($storedPosition !== null && $targetPosition <= $storedPosition) {
            return ReadWatermarkAdvanceResult::unchanged($member);
        }

        $updated = $this->member(space: $space)->newQuery()
            ->whereKey(Values::string($member->getKey()))
            ->whereNull('left_at')
            ->where(function ($query) use ($targetPosition): void {
                $query->whereNull('last_read_position')
                    ->orWhere('last_read_position', '<', $targetPosition);
            })
            ->update([
                'last_read_position' => $targetPosition,
                'last_read_message_id' => $lastReadMessageId,
                'last_read_at' => $readAt,
                'unread_count' => 0,
                'updated_at' => now(),
            ]);

        if ($updated !== 1) {
            $member->refresh();

            return ReadWatermarkAdvanceResult::unchanged($member);
        }

        $member->refresh();

        return ReadWatermarkAdvanceResult::created($member, $lastReadMessageId);
    }

    public function lockMembershipTransition(
        string $channelId,
        ActorRef $userId,
        ?string $space = null,
    ): MembershipTransitionContext {
        $channel = $this->channel(space: $space)->newQuery()
            ->whereKey($channelId)
            ->lockForUpdate()
            ->first();

        if ($channel === null) {
            throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$channelId}].");
        }

        $member = $this->member(space: $space)->newQuery()
            ->where('channel_id', $channelId)
            ->where('user_type', $userId->type)->where('user_id', $userId->id)
            ->lockForUpdate()
            ->first();

        return new MembershipTransitionContext(
            channel: $channel,
            userId: $userId,
            member: $member,
            space: $space,
        );
    }

    public function lockChannelForSend(string $channelId, ?string $space = null): Channel
    {
        $channel = $this->channel(space: $space)->newQuery()
            ->whereKey($channelId)
            ->lockForUpdate()
            ->first();

        if ($channel === null) {
            throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$channelId}].");
        }

        return $channel;
    }

    public function projectLastMessageIfNewer(Channel $channel, Message $message): void
    {
        $position = Values::integer($message->position);
        $space = $channel->chatomSpaceId();
        $spaceId = $space;
        $lastId = $channel->last_message_id;

        if ($lastId !== null) {
            $resolved = $this->spaces->get($spaceId);
            /** @var class-string<Message> $class */
            $class = $resolved->model('message');
            $last = (new $class)->newQuery()->find($lastId);

            if ($last !== null && Values::integer($last->position) >= $position) {
                return;
            }
        }

        $channel->forceFill([
            'last_message_id' => Values::string($message->getKey()),
            'last_message_at' => $message->getAttribute('created_at') ?? now(),
        ])->save();
    }

    public function transitionMembershipAdd(
        MembershipTransitionContext $context,
        MemberRole $role,
        bool $bootstrap = false,
    ): MembershipTransitionResult {
        if (! $bootstrap && (bool) $context->channel->getAttribute('frozen')) {
            return MembershipTransitionResult::rejected(MembershipTransitionCode::Frozen);
        }

        $member = $context->member;
        $channelId = Values::string($context->channel->getKey());

        if (! $member instanceof ChannelMember) {
            $member = $this->member(space: $context->space)->newQuery()->create([
                'channel_id' => $channelId,
                'user_type' => $context->userId->type, 'user_id' => $context->userId->id,
                'channel_role' => $role,
                'revision' => 1,
                'joined_at' => now(),
                'notifications' => true,
            ]);
            $this->projectMemberCount(context: $context);

            return MembershipTransitionResult::created($member);
        }

        if ($member->left_at === null) {
            if ($member->channel_role === $role) {
                return MembershipTransitionResult::unchanged($member);
            }

            return MembershipTransitionResult::rejected(MembershipTransitionCode::InvalidIntent);
        }

        $member->forceFill([
            'channel_role' => $role,
            'left_at' => null,
            'joined_at' => now(),
        ])->save();
        $this->projectMemberCount(context: $context);

        return MembershipTransitionResult::created($member);
    }

    public function transitionMembershipRemove(
        MembershipTransitionContext $context,
    ): MembershipTransitionResult {
        if ((bool) $context->channel->getAttribute('frozen')) {
            return MembershipTransitionResult::rejected(MembershipTransitionCode::Frozen);
        }

        $member = $context->member;

        if (! $member instanceof ChannelMember || $member->left_at !== null) {
            return MembershipTransitionResult::unchanged($member);
        }

        if ($member->channel_role === MemberRole::Owner && $this->activeOwnerCount(context: $context) <= 1) {
            return MembershipTransitionResult::rejected(MembershipTransitionCode::InvalidIntent);
        }

        $member->forceFill(['left_at' => now()])->save();
        $this->projectMemberCount(context: $context);

        return MembershipTransitionResult::created($member);
    }

    public function transitionMembershipRole(
        MembershipTransitionContext $context,
        MemberRole $role,
        int $expectedRevision,
    ): MembershipTransitionResult {
        if ((bool) $context->channel->getAttribute('frozen')) {
            return MembershipTransitionResult::rejected(MembershipTransitionCode::Frozen);
        }

        $member = $context->member;

        if (! $member instanceof ChannelMember || $member->left_at !== null) {
            return MembershipTransitionResult::rejected(MembershipTransitionCode::InvalidIntent);
        }

        if ($member->revision !== $expectedRevision) {
            return MembershipTransitionResult::rejected(MembershipTransitionCode::StaleRevision);
        }

        if ($member->channel_role === $role) {
            return MembershipTransitionResult::unchanged($member);
        }

        if ($member->channel_role === MemberRole::Owner
            && $role !== MemberRole::Owner
            && $this->activeOwnerCount(context: $context) <= 1) {
            return MembershipTransitionResult::rejected(MembershipTransitionCode::InvalidIntent);
        }

        $previous = $member->channel_role;
        $member->forceFill([
            'channel_role' => $role,
            'revision' => $expectedRevision + 1,
        ])->save();

        return MembershipTransitionResult::created(member: $member, previousRole: $previous);
    }

    public function transitionMembershipMute(
        MembershipTransitionContext $context,
        ?DateTimeInterface $until,
    ): MembershipTransitionResult {
        if ((bool) $context->channel->getAttribute('frozen')) {
            return MembershipTransitionResult::rejected(MembershipTransitionCode::Frozen);
        }

        $member = $context->member;

        if (! $member instanceof ChannelMember || $member->left_at !== null) {
            return MembershipTransitionResult::rejected(MembershipTransitionCode::InvalidIntent);
        }

        $normalized = $until instanceof DateTimeInterface ? Date::instance($until) : null;

        if ($member->muted_until === null ? ! $normalized instanceof Carbon : ($normalized instanceof Carbon && $member->muted_until->equalTo($normalized))) {
            return MembershipTransitionResult::unchanged($member);
        }

        $member->forceFill(['muted_until' => $normalized])->save();

        return MembershipTransitionResult::created($member);
    }

    public function addMember(
        string $channelId,
        ActorRef $userId,
        MemberRole $role,
        ?string $space = null,
    ): ChannelMember {
        $context = $this->lockMembershipTransition(
            channelId: $channelId,
            userId: $userId,
            space: $space,
        );
        $result = $this->transitionMembershipAdd(context: $context, role: $role);

        if ($result->code === MembershipTransitionCode::InvalidIntent && $context->member instanceof ChannelMember) {
            return $context->member->fresh() ?? $context->member;
        }

        if (! $result->member instanceof ChannelMember) {
            throw NotAMemberException::forMessage(
                "Membership add for [{$userId}] in channel [{$channelId}] was rejected [{$result->code->value}].",
            );
        }

        return $result->member;
    }

    public function removeMember(string $channelId, ActorRef $userId, ?string $space = null): void
    {
        $context = $this->lockMembershipTransition(
            channelId: $channelId,
            userId: $userId,
            space: $space,
        );
        $this->transitionMembershipRemove(context: $context);
    }

    /**
     * Set channels.member_count to the authoritative active roster size under the lock.
     */
    private function projectMemberCount(MembershipTransitionContext $context): void
    {
        $channelId = Values::string($context->channel->getKey());
        $active = $this->member(space: $context->space)->newQuery()
            ->where('channel_id', $channelId)
            ->whereNull('left_at')
            ->count();

        $context->channel->forceFill(['member_count' => $active])->save();
    }

    private function activeOwnerCount(MembershipTransitionContext $context): int
    {
        return $this->member(space: $context->space)->newQuery()
            ->where('channel_id', Values::string($context->channel->getKey()))
            ->whereNull('left_at')
            ->where('channel_role', MemberRole::Owner)
            ->count();
    }

    public function updateMemberRole(
        string $channelId,
        ActorRef $userId,
        MemberRole $role,
        ?string $space = null,
    ): ChannelMember {
        $context = $this->lockMembershipTransition(
            channelId: $channelId,
            userId: $userId,
            space: $space,
        );

        if (! $context->member instanceof ChannelMember) {
            throw NotAMemberException::forMessage(
                "Actor [{$userId}] is not an active member of channel [{$channelId}].",
            );
        }

        $result = $this->transitionMembershipRole(
            context: $context,
            role: $role,
            expectedRevision: $context->member->revision,
        );

        if (! $result->member instanceof ChannelMember) {
            throw NotAMemberException::forMessage(
                "Role change for [{$userId}] in channel [{$channelId}] was rejected [{$result->code->value}].",
            );
        }

        return $result->member;
    }

    public function setMemberMute(
        string $channelId,
        ActorRef $userId,
        ?DateTimeInterface $until,
        ?string $space = null,
    ): ChannelMember {
        $context = $this->lockMembershipTransition(
            channelId: $channelId,
            userId: $userId,
            space: $space,
        );
        $result = $this->transitionMembershipMute(context: $context, until: $until);

        if (! $result->member instanceof ChannelMember) {
            throw NotAMemberException::forMessage(
                "Mute for [{$userId}] in channel [{$channelId}] was rejected [{$result->code->value}].",
            );
        }

        return $result->member;
    }

    public function isMember(string $channelId, ActorRef $userId, ?string $space = null): bool
    {
        return $this->memberOf(channelId: $channelId, userId: $userId, space: $space) instanceof ChannelMember;
    }

    public function roleOf(string $channelId, ActorRef $userId, ?string $space = null): ?MemberRole
    {
        return $this->memberOf(channelId: $channelId, userId: $userId, space: $space)?->channel_role;
    }

    public function notifiableMemberIds(string $channelId, ActorRef $exceptUserId, ?string $space = null): Collection
    {
        return $this->member(space: $space)->newQuery()
            ->where('channel_id', $channelId)
            ->whereNull('left_at')
            ->where('notifications', true)
            ->where(fn (Builder $query) => $query->where('user_type', '!=', $exceptUserId->type)->orWhere('user_id', '!=', $exceptUserId->id))
            ->get()->map(static fn (ChannelMember $member): int|string => $member->user_id)->values();
    }

    /**
     * Restrict a channel query to rows the actor currently occupies without
     * plucking membership ids into PHP (CH-107).
     *
     * @param  Builder<Channel>  $query
     */
    private function restrictToMemberChannels(Builder $query, ActorRef $userId, ?string $space): void
    {
        $channel = $this->channel(space: $space);
        $member = $this->member(space: $space);
        $channelsTable = $channel->getTable();
        $membersTable = $member->getTable();
        $key = $channel->getKeyName();

        $query->whereExists(function (\Illuminate\Database\Query\Builder $sub) use ($channelsTable, $membersTable, $key, $userId): void {
            $sub->selectRaw('1')
                ->from($membersTable)
                ->whereColumn("{$membersTable}.channel_id", "{$channelsTable}.{$key}")
                ->where("{$membersTable}.user_type", $userId->type)->where("{$membersTable}.user_id", $userId->id)
                ->whereNull("{$membersTable}.left_at");
        });
    }

    private function channel(?string $space): Channel
    {
        $resolved = $this->spaces->get($space ?? 'default');

        /** @var class-string<Channel> $class */
        $class = $resolved->model('channel');
        $channel = new $class;
        $this->transactions->assertSame(space: $resolved->spaceId(), model: $channel);

        return $channel;
    }

    private function member(?string $space): ChannelMember
    {
        $resolved = $this->spaces->get($space ?? 'default');

        /** @var class-string<ChannelMember> $class */
        $class = $resolved->model('member');
        $member = new $class;
        $this->transactions->assertSame(space: $resolved->spaceId(), model: $member);

        return $member;
    }

    private function message(?string $space): Message
    {
        $resolved = $this->spaces->get($space ?? 'default');

        /** @var class-string<Message> $class */
        $class = $resolved->model('message');
        $message = new $class;
        $this->transactions->assertSame(space: $resolved->spaceId(), model: $message);

        return $message;
    }
}
