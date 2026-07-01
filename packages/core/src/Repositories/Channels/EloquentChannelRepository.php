<?php

declare(strict_types=1);

namespace Chatom\Repositories\Channels;

use Chatom\Contracts\Channels\ChannelRepository;
use Chatom\Enums\Members\MemberRole;
use Chatom\Exceptions\NotAMemberException;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Members\ChannelMember;
use Chatom\Panels\PanelRegistry;
use Chatom\Support\Config;
use DateTimeInterface;
use Illuminate\Contracts\Pagination\CursorPaginator;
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
        $channel->fill($attributes);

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

        $channelIds = $this->member(panel: $panel)->newQuery()
            ->where('user_id', $userId)
            ->whereNull('left_at')
            ->pluck('channel_id');

        $channel = $this->channel(panel: $panel);

        $query = $channel->newQuery()
            ->whereIn($channel->getKeyName(), $channelIds)
            ->when($type !== null, fn ($q) => $q->where('type', $type))
            ->when(! $includeArchived, fn ($q) => $q->whereNull('archived_at'))
            ->orderByDesc('last_message_at')
            ->orderByDesc($channel->getKeyName());

        return $query->cursorPaginate(
            perPage: $limit,
            cursor: $cursor !== null ? Cursor::fromEncoded($cursor) : null,
        );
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
        $channelIds = $this->member(panel: $panel)->newQuery()
            ->where('user_id', $userId)
            ->whereNull('left_at')
            ->pluck('channel_id');

        return $this->channel(panel: $panel)->newQuery()
            ->whereIn($this->channel(panel: $panel)->getKeyName(), $channelIds)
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

    public function addMember(
        string $channelId,
        string|int $userId,
        MemberRole $role,
        ?string $panel = null,
    ): ChannelMember {
        $member = $this->member(panel: $panel)->newQuery()
            ->where('channel_id', $channelId)
            ->where('user_id', $userId)
            ->first();

        if ($member === null) {
            $member = $this->member(panel: $panel)->newQuery()->create([
                'channel_id' => $channelId,
                'user_id' => $userId,
                'channel_role' => $role,
                'joined_at' => now(),
                'notifications' => true,
            ]);

            $this->adjustMemberCount(channelId: $channelId, delta: 1, panel: $panel);

            return $member;
        }

        // Only a previously-left member rejoining changes the active count; a
        // role change on an already-active member leaves member_count untouched.
        $wasInactive = $member->left_at !== null;

        $member->forceFill([
            'channel_role' => $role,
            'left_at' => null,
            'joined_at' => $wasInactive ? now() : $member->joined_at,
        ])->save();

        if ($wasInactive) {
            $this->adjustMemberCount(channelId: $channelId, delta: 1, panel: $panel);
        }

        return $member;
    }

    public function removeMember(string $channelId, string|int $userId, ?string $panel = null): void
    {
        $member = $this->memberOf(channelId: $channelId, userId: $userId, panel: $panel);

        // memberOf only returns active members (left_at is null), so a hit here is
        // always an active member leaving — decrement once, idempotently.
        if ($member === null) {
            return;
        }

        $member->forceFill(['left_at' => now()])->save();

        $this->adjustMemberCount(channelId: $channelId, delta: -1, panel: $panel);
    }

    /**
     * Keep the denormalised channels.member_count in sync with active membership.
     * Runs inside the caller's transaction (alongside the membership write) and is
     * clamped at zero so a stray decrement can never make the counter negative.
     */
    private function adjustMemberCount(string $channelId, int $delta, ?string $panel): void
    {
        $query = $this->channel(panel: $panel)->newQuery()->whereKey($channelId);

        if ($delta >= 0) {
            $query->increment('member_count', $delta);

            return;
        }

        $query->where('member_count', '>=', abs($delta))->decrement('member_count', abs($delta));
    }

    public function updateMemberRole(
        string $channelId,
        string|int $userId,
        MemberRole $role,
        ?string $panel = null,
    ): ChannelMember {
        $member = $this->requireMember(channelId: $channelId, userId: $userId, panel: $panel);

        $member->forceFill(['channel_role' => $role])->save();

        return $member;
    }

    public function setMemberMute(
        string $channelId,
        string|int $userId,
        ?DateTimeInterface $until,
        ?string $panel = null,
    ): ChannelMember {
        $member = $this->requireMember(channelId: $channelId, userId: $userId, panel: $panel);

        $member->forceFill(['muted_until' => $until !== null ? Carbon::instance($until) : null])->save();

        return $member;
    }

    public function isMember(string $channelId, string|int $userId, ?string $panel = null): bool
    {
        return $this->memberOf(channelId: $channelId, userId: $userId, panel: $panel) !== null;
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

    private function requireMember(string $channelId, string|int $userId, ?string $panel): ChannelMember
    {
        $member = $this->memberOf(channelId: $channelId, userId: $userId, panel: $panel);

        if ($member === null) {
            throw new NotAMemberException(
                "Actor [{$userId}] is not an active member of channel [{$channelId}].",
            );
        }

        return $member;
    }

    private function channel(?string $panel): Channel
    {
        /** @var class-string<Channel> $class */
        $class = $this->panels->get($panel ?? 'default')->model('channel');

        return new $class;
    }

    private function member(?string $panel): ChannelMember
    {
        /** @var class-string<ChannelMember> $class */
        $class = $this->panels->get($panel ?? 'default')->model('member');

        return new $class;
    }
}
