<?php

declare(strict_types=1);

namespace Chatom\Contracts;

use Chatom\Enums\MemberRole;
use Chatom\Models\Channel;
use Chatom\Models\ChannelMember;
use Illuminate\Support\Collection;

/**
 * Read/store access to channels and the membership lookups the send pipeline
 * needs, resolved panel-aware (D3/D13): models and physical tables come from the
 * panel map. The optional $panel argument selects the panel; null resolves the
 * default panel through the central PanelRegistry.
 */
interface ChannelRepository
{
    /**
     * Persist a new channel from already-validated attributes. Stays inside the
     * caller's transaction and dispatches no events.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function create(array $attributes, ?string $panel = null): Channel;

    /**
     * Look up a channel by its key within a panel, or null when absent.
     */
    public function find(string $id, ?string $panel = null): ?Channel;

    /**
     * The canonical direct (1:1) channel for an ordered participant pair, or
     * null (D15: a deterministic id keeps one channel per pair).
     */
    public function findDirectChannel(string $channelId, ?string $panel = null): ?Channel;

    /**
     * Active channels an actor belongs to, newest-activity first.
     *
     * @return Collection<int, Channel>
     */
    public function getForUser(string|int $userId, ?string $panel = null): Collection;

    /**
     * Mark a channel archived (soft archive via archived_at).
     */
    public function archive(Channel $channel): void;

    /**
     * The active membership of an actor in a channel, or null when they are not
     * a current member (left_at is null = active).
     */
    public function memberOf(string $channelId, string|int $userId, ?string $panel = null): ?ChannelMember;

    /**
     * Whether an actor is an active member of a channel.
     */
    public function isMember(string $channelId, string|int $userId, ?string $panel = null): bool;

    /**
     * The role an actor holds in a channel, or null when they are not a member.
     */
    public function roleOf(string $channelId, string|int $userId, ?string $panel = null): ?MemberRole;

    /**
     * Ids of active members of a channel who have notifications enabled,
     * excluding the given actor. Drives offline push fan-out.
     *
     * @return Collection<int, string|int>
     */
    public function notifiableMemberIds(string $channelId, string|int $exceptUserId, ?string $panel = null): Collection;
}
