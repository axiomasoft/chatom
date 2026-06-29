<?php

declare(strict_types=1);

namespace Chatom\Repositories\Eloquent;

use Chatom\Contracts\ChannelRepository;
use Chatom\Enums\MemberRole;
use Chatom\Models\Channel;
use Chatom\Models\ChannelMember;
use Chatom\Panels\PanelRegistry;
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
        $channel->save();

        return $channel;
    }

    public function find(string $id, ?string $panel = null): ?Channel
    {
        return $this->channel(panel: $panel)->newQuery()->find($id);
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
