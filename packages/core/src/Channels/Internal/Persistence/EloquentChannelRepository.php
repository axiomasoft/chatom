<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Persistence;

use Chatom\Channels\Contracts\ChannelRepository;
use Chatom\Channels\Data\ChannelTransitionResult;
use Chatom\Channels\Enums\ChannelTransitionCode;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Config;
use Chatom\Members\Data\MembershipTransitionContext;
use Chatom\Members\Data\MembershipTransitionResult;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Enums\MembershipTransitionCode;
use Chatom\Members\Exceptions\NotAMemberException;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\PositionSource;
use Chatom\Messages\Models\Message;
use Chatom\ReadState\Data\ReadWatermarkAdvanceResult;
use Chatom\Spaces\PanelRegistry;
use Chatom\Spaces\PanelTransaction;
use DateTimeInterface;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Eloquent-backed channel store/read plus the membership lookups the send
 * pipeline relies on (AuthorizeSender). Resolved panel-aware (D3/D13): channel
 * and member model classes come from the panel's model map. Opens no
 * transactions and dispatches no events.
 */
final readonly class EloquentChannelRepository implements ChannelRepository
{
    public function __construct(
        private PanelRegistry $panels,
    ) {}

    public function create(array $attributes, ?string $panel = null): Channel
    {
        $channel = $this->channel(panel: $panel);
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

    public function lockChannelTransition(string $channelId, ?string $panel = null): Channel
    {
        return $this->channel(panel: $panel)->newQuery()
            ->withTrashed()
            ->whereKey($channelId)
            ->lockForUpdate()
            ->first()
            ?? throw new ChannelNotFoundException("Unknown chatom channel [{$channelId}].");
    }

    /** @param array<string, mixed> $attributes */
    public function transitionChannelUpdate(Channel $channel, array $attributes, int $expectedRevision): ChannelTransitionResult
    {
        if ($channel->trashed()) {
            return ChannelTransitionResult::rejected(ChannelTransitionCode::InvalidIntent);
        }

        if ((int) $channel->revision !== $expectedRevision) {
            return ChannelTransitionResult::rejected(ChannelTransitionCode::StaleRevision);
        }

        $channel->fill($attributes);

        if (! $channel->isDirty()) {
            return ChannelTransitionResult::unchanged($channel);
        }

        $updated = $channel->newQuery()
            ->whereKey($channel->getKey())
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

        if ((int) $channel->revision !== $expectedRevision) {
            return ChannelTransitionResult::rejected(ChannelTransitionCode::StaleRevision);
        }

        $updated = $channel->newQuery()
            ->whereKey($channel->getKey())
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

        return ChannelTransitionResult::created($channel->newQuery()->withTrashed()->find($channel->getKey()) ?? $channel);
    }

    public function find(string $id, ?string $panel = null): ?Channel
    {
        return $this->channel(panel: $panel)->newQuery()->find($id);
    }

    public function paginateForUser(
        string|int $userId,
        ?string $type = null,
        bool $includeArchived = false,
        ?string $cursor = null,
        int $limit = 50,
        ?string $panel = null,
    ): CursorPaginator {
        $limit = min($limit, Config::paginationMax());

        $channel = $this->channel(panel: $panel);

        $query = $channel->newQuery();
        $this->restrictToMemberChannels(query: $query, userId: $userId, panel: $panel);
        $query
            ->when($type !== null, fn ($q) => $q->where('type', $type))
            ->when(! $includeArchived, fn ($q) => $q->whereNull('archived_at'))
            ->orderByDesc('last_message_at')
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
        ?string $panel = null,
    ): CursorPaginator {
        $limit = min($limit, Config::paginationMax());
        $model = $this->member(panel: $panel);

        return $model->newQuery()
            ->where('channel_id', $channelId)
            ->whereNull('left_at')
            ->orderBy($model->getKeyName())
            ->cursorPaginate(
                perPage: $limit,
                cursor: $cursor !== null ? Cursor::fromEncoded($cursor) : null,
            );
    }

    public function totalUnreadForUser(string|int $userId, ?string $panel = null): int
    {
        $member = $this->member(panel: $panel);
        $message = $this->message(panel: $panel);
        $membersTable = $member->getTable();
        $messagesTable = $message->getTable();

        return (int) $message->getConnection()->table($messagesTable)
            ->join($membersTable, function ($join) use ($membersTable, $messagesTable, $userId): void {
                $join->on("{$membersTable}.channel_id", '=', "{$messagesTable}.channel_id")
                    ->where("{$membersTable}.user_id", '=', $userId)
                    ->whereNull("{$membersTable}.left_at");
            })
            ->where("{$messagesTable}.sender_id", '!=', $userId)
            ->where("{$messagesTable}.silent", false)
            ->whereNotIn("{$messagesTable}.status", [MessageStatus::Pending->value, MessageStatus::Hidden->value])
            ->where("{$messagesTable}.position_source", PositionSource::Commit->value)
            ->whereNull("{$messagesTable}.deleted_at")
            ->where(function ($query) use ($membersTable, $messagesTable): void {
                $query->whereNull("{$membersTable}.last_read_position")
                    ->orWhereColumn("{$messagesTable}.position", '>', "{$membersTable}.last_read_position");
            })
            ->count();
    }

    public function findDirectChannel(string $channelId, ?string $panel = null): ?Channel
    {
        return $this->channel(panel: $panel)->newQuery()
            ->whereKey($channelId)
            ->where('type', 'direct')
            ->first();
    }

    public function getForUser(string|int $userId, ?string $panel = null): Collection
    {
        $channel = $this->channel(panel: $panel);
        $query = $channel->newQuery();
        $this->restrictToMemberChannels(query: $query, userId: $userId, panel: $panel);

        return $query
            ->orderByDesc('last_message_at')
            ->get();
    }

    public function archive(Channel $channel): void
    {
        $channel->forceFill(['archived_at' => now()])->save();
    }

    public function memberOf(string $channelId, string|int $userId, ?string $panel = null): ?ChannelMember
    {
        return $this->member(panel: $panel)->newQuery()
            ->where('channel_id', $channelId)
            ->where('user_id', $userId)
            ->whereNull('left_at')
            ->first();
    }

    public function activeMembers(string $channelId, ?string $panel = null): Collection
    {
        return $this->member(panel: $panel)->newQuery()
            ->where('channel_id', $channelId)
            ->whereNull('left_at')
            ->get();
    }

    public function membershipsOf(string|int $userId, ?string $panel = null): Collection
    {
        return $this->member(panel: $panel)->newQuery()
            ->where('user_id', $userId)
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
        string|int $userId,
        ?string $panel = null,
    ): ?ChannelMember {
        return $this->member(panel: $panel)->newQuery()
            ->where('channel_id', $channelId)
            ->where('user_id', $userId)
            ->whereNull('left_at')
            ->lockForUpdate()
            ->first();
    }

    public function advanceReadWatermark(
        ChannelMember $member,
        int $targetPosition,
        string $lastReadMessageId,
        DateTimeInterface $readAt,
        ?string $panel = null,
    ): ReadWatermarkAdvanceResult {
        $stored = $member->getAttribute('last_read_position');
        $storedPosition = $stored === null ? null : (int) $stored;

        if ($storedPosition !== null && $targetPosition <= $storedPosition) {
            return ReadWatermarkAdvanceResult::unchanged($member);
        }

        $updated = $this->member(panel: $panel)->newQuery()
            ->whereKey($member->getKey())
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
        string|int $userId,
        ?string $panel = null,
    ): MembershipTransitionContext {
        $channel = $this->channel(panel: $panel)->newQuery()
            ->whereKey($channelId)
            ->lockForUpdate()
            ->first();

        if ($channel === null) {
            throw new ChannelNotFoundException("Unknown chatom channel [{$channelId}].");
        }

        $member = $this->member(panel: $panel)->newQuery()
            ->where('channel_id', $channelId)
            ->where('user_id', $userId)
            ->lockForUpdate()
            ->first();

        return new MembershipTransitionContext(
            channel: $channel,
            userId: $userId,
            member: $member,
            panel: $panel,
        );
    }

    public function lockChannelForSend(string $channelId, ?string $panel = null): Channel
    {
        $channel = $this->channel(panel: $panel)->newQuery()
            ->whereKey($channelId)
            ->lockForUpdate()
            ->first();

        if ($channel === null) {
            throw new ChannelNotFoundException("Unknown chatom channel [{$channelId}].");
        }

        return $channel;
    }

    public function projectLastMessageIfNewer(Channel $channel, Message $message): void
    {
        $position = (int) $message->getAttribute('position');
        $panel = $channel->getAttribute('panel');
        $panelId = is_string($panel) && $panel !== '' ? $panel : 'default';
        $lastId = $channel->getAttribute('last_message_id');

        if ($lastId !== null) {
            $resolved = $this->panels->get($panelId);
            /** @var class-string<Message> $class */
            $class = $resolved->model('message');
            $last = (new $class)->newQuery()->find($lastId);

            if ($last !== null && (int) $last->getAttribute('position') >= $position) {
                return;
            }
        }

        $channel->forceFill([
            'last_message_id' => $message->getKey(),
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
        $channelId = (string) $context->channel->getKey();

        if (! $member instanceof ChannelMember) {
            $member = $this->member(panel: $context->panel)->newQuery()->create([
                'channel_id' => $channelId,
                'user_id' => $context->userId,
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

        if ((int) $member->revision !== $expectedRevision) {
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

        $normalized = $until instanceof DateTimeInterface ? Carbon::instance($until) : null;

        if ($member->muted_until == $normalized) {
            return MembershipTransitionResult::unchanged($member);
        }

        $member->forceFill(['muted_until' => $normalized])->save();

        return MembershipTransitionResult::created($member);
    }

    public function addMember(
        string $channelId,
        string|int $userId,
        MemberRole $role,
        ?string $panel = null,
    ): ChannelMember {
        $context = $this->lockMembershipTransition(
            channelId: $channelId,
            userId: $userId,
            panel: $panel,
        );
        $result = $this->transitionMembershipAdd(context: $context, role: $role);

        if ($result->code === MembershipTransitionCode::InvalidIntent && $context->member instanceof ChannelMember) {
            return $context->member->fresh() ?? $context->member;
        }

        if (! $result->member instanceof ChannelMember) {
            throw new NotAMemberException(
                "Membership add for [{$userId}] in channel [{$channelId}] was rejected [{$result->code->value}].",
            );
        }

        return $result->member;
    }

    public function removeMember(string $channelId, string|int $userId, ?string $panel = null): void
    {
        $context = $this->lockMembershipTransition(
            channelId: $channelId,
            userId: $userId,
            panel: $panel,
        );
        $this->transitionMembershipRemove(context: $context);
    }

    /**
     * Set channels.member_count to the authoritative active roster size under the lock.
     */
    private function projectMemberCount(MembershipTransitionContext $context): void
    {
        $channelId = (string) $context->channel->getKey();
        $active = $this->member(panel: $context->panel)->newQuery()
            ->where('channel_id', $channelId)
            ->whereNull('left_at')
            ->count();

        $context->channel->forceFill(['member_count' => $active])->save();
    }

    private function activeOwnerCount(MembershipTransitionContext $context): int
    {
        return $this->member(panel: $context->panel)->newQuery()
            ->where('channel_id', $context->channel->getKey())
            ->whereNull('left_at')
            ->where('channel_role', MemberRole::Owner)
            ->count();
    }

    public function updateMemberRole(
        string $channelId,
        string|int $userId,
        MemberRole $role,
        ?string $panel = null,
    ): ChannelMember {
        $context = $this->lockMembershipTransition(
            channelId: $channelId,
            userId: $userId,
            panel: $panel,
        );

        if (! $context->member instanceof ChannelMember) {
            throw new NotAMemberException(
                "Actor [{$userId}] is not an active member of channel [{$channelId}].",
            );
        }

        $result = $this->transitionMembershipRole(
            context: $context,
            role: $role,
            expectedRevision: (int) $context->member->revision,
        );

        if (! $result->member instanceof ChannelMember) {
            throw new NotAMemberException(
                "Role change for [{$userId}] in channel [{$channelId}] was rejected [{$result->code->value}].",
            );
        }

        return $result->member;
    }

    public function setMemberMute(
        string $channelId,
        string|int $userId,
        ?DateTimeInterface $until,
        ?string $panel = null,
    ): ChannelMember {
        $context = $this->lockMembershipTransition(
            channelId: $channelId,
            userId: $userId,
            panel: $panel,
        );
        $result = $this->transitionMembershipMute(context: $context, until: $until);

        if (! $result->member instanceof ChannelMember) {
            throw new NotAMemberException(
                "Mute for [{$userId}] in channel [{$channelId}] was rejected [{$result->code->value}].",
            );
        }

        return $result->member;
    }

    public function isMember(string $channelId, string|int $userId, ?string $panel = null): bool
    {
        return $this->memberOf(channelId: $channelId, userId: $userId, panel: $panel) instanceof ChannelMember;
    }

    public function roleOf(string $channelId, string|int $userId, ?string $panel = null): ?MemberRole
    {
        return $this->memberOf(channelId: $channelId, userId: $userId, panel: $panel)?->channel_role;
    }

    public function notifiableMemberIds(string $channelId, string|int $exceptUserId, ?string $panel = null): Collection
    {
        return $this->member(panel: $panel)->newQuery()
            ->where('channel_id', $channelId)
            ->whereNull('left_at')
            ->where('notifications', true)
            ->where('user_id', '!=', $exceptUserId)
            ->pluck('user_id');
    }

    /**
     * Restrict a channel query to rows the actor currently occupies without
     * plucking membership ids into PHP (CH-107).
     *
     * @param  Builder<Channel>  $query
     */
    private function restrictToMemberChannels(Builder $query, string|int $userId, ?string $panel): void
    {
        $channel = $this->channel(panel: $panel);
        $member = $this->member(panel: $panel);
        $channelsTable = $channel->getTable();
        $membersTable = $member->getTable();
        $key = $channel->getKeyName();

        $query->whereExists(function ($sub) use ($channelsTable, $membersTable, $key, $userId): void {
            $sub->selectRaw('1')
                ->from($membersTable)
                ->whereColumn("{$membersTable}.channel_id", "{$channelsTable}.{$key}")
                ->where("{$membersTable}.user_id", $userId)
                ->whereNull("{$membersTable}.left_at");
        });
    }

    private function channel(?string $panel): Channel
    {
        $resolved = $this->panels->get($panel ?? 'default');

        /** @var class-string<Channel> $class */
        $class = $resolved->model('channel');
        $channel = new $class;
        PanelTransaction::assertSame(panel: $resolved, model: $channel);

        return $channel;
    }

    private function member(?string $panel): ChannelMember
    {
        $resolved = $this->panels->get($panel ?? 'default');

        /** @var class-string<ChannelMember> $class */
        $class = $resolved->model('member');
        $member = new $class;
        PanelTransaction::assertSame(panel: $resolved, model: $member);

        return $member;
    }

    private function message(?string $panel): Message
    {
        $resolved = $this->panels->get($panel ?? 'default');

        /** @var class-string<Message> $class */
        $class = $resolved->model('message');
        $message = new $class;
        PanelTransaction::assertSame(panel: $resolved, model: $message);

        return $message;
    }
}
