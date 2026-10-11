<?php

declare(strict_types=1);

namespace Chatom\Forum\ReadState\Internal\Persistence;

use Chatom\Actors\Data\ActorRef;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\ReadState\Internal\Models\ForumTopicUserState;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionLevel;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionTarget;
use Chatom\Forum\Subscriptions\Internal\Models\ForumSubscription;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

/**
 * Read side of the forum read-state store: resolving a post's ordinal within a topic,
 * the topic's latest post ordinal, and the BATCHED per-viewer watermark + muted-topic
 * lookups the read path merges. Opens no transactions and performs no mutations.
 *
 * A forum has no stored per-post sequence column (the hot messages table stays narrow,
 * plan §core), so a "post number" is DERIVED: the 1-based ordinal of a message within
 * its topic channel, ordered by (created_at, id) over the visible posts (not deleted,
 * pending or hidden) — the same flat order the topic renders to a member. The topic's
 * latest post number is that channel's visible post count. A withheld post is not
 * counted for any viewer, so neither a count nor an ordinal tells that one exists, and
 * every viewer's watermark stays on one scale.
 *
 * Every message read hits the FORUM space's messages table (forum_messages) via the
 * per-space table name resolved from the SpaceDefinitions, never the default messenger.
 */
final readonly class ForumReadStateReadRepository
{
    /** The statuses withheld from the stream (MessageStatus::isHiddenFromStream), counted for no viewer. */
    private const array WITHHELD = [MessageStatus::Pending->value, MessageStatus::Hidden->value];

    public function __construct(private ForumSettings $forumSettings) {}

    /**
     * The 1-based ordinal of a message within its topic channel, or null when the
     * message is not a visible post of the channel (the caller turns that into a 422 — a
     * message_id not in the topic). Counts visible posts up to and including the target
     * by (created_at, id), the flat render order.
     */
    public function postNumberOf(string $channelId, string $messageId): ?int
    {
        $message = new ForumMessage;

        if (! $message->acceptsChatomKey($channelId) || ! $message->acceptsChatomKey($messageId)) {
            return null;
        }

        $messages = $this->spaceTable('messages');

        $target = $this->spaceConnection()->table($messages)
            ->where('id', $messageId)
            ->where('channel_id', $channelId)
            ->whereNull('deleted_at')
            ->whereNotIn('status', self::WITHHELD)
            ->first(['created_at', 'id']);

        if ($target === null) {
            return null;
        }

        // Ordinal = count of visible posts at or before the target in flat order.
        // The (created_at, id) tuple comparison matches the render sort and is stable.
        $ordinal = $this->spaceConnection()->table($messages)
            ->where('channel_id', $channelId)
            ->whereNull('deleted_at')
            ->whereNotIn('status', self::WITHHELD)
            ->where(function (Builder $query) use ($target): void {
                $query->where('created_at', '<', $target->created_at)
                    ->orWhere(function (Builder $tie) use ($target): void {
                        $tie->where('created_at', '=', $target->created_at)
                            ->where('id', '<=', $target->id);
                    });
            })
            ->count();

        return $ordinal;
    }

    /**
     * The topic's latest post ordinal — the visible post count of the channel. The
     * unread indicator compares the viewer's watermark against this.
     */
    public function latestPostNumber(string $channelId): int
    {
        return $this->spaceConnection()->table($this->spaceTable('messages'))
            ->where('channel_id', $channelId)
            ->whereNull('deleted_at')
            ->whereNotIn('status', self::WITHHELD)
            ->count();
    }

    /**
     * The latest post ordinal for EVERY channel on the page, in ONE batched grouped
     * query keyed by channel id (no per-topic N+1). A channel with no posts is absent
     * (the caller defaults it to 0).
     *
     * @param  array<int, string>  $channelIds
     * @return array<string, int> channel id => visible post count
     */
    public function latestPostNumbersFor(array $channelIds): array
    {
        $channelIds = $this->normalizeIds($channelIds);

        if ($channelIds === []) {
            return [];
        }

        $rows = $this->spaceConnection()->table($this->spaceTable('messages'))
            ->whereIn('channel_id', $channelIds)
            ->whereNull('deleted_at')
            ->whereNotIn('status', self::WITHHELD)
            ->groupBy('channel_id')
            ->selectRaw('channel_id, COUNT(*) as post_count')
            ->pluck('post_count', 'channel_id');

        $counts = [];

        foreach ($rows as $channelId => $postCount) {
            $counts[(string) $channelId] = StoredValue::integer($postCount);
        }

        return $counts;
    }

    /**
     * The viewer's watermark on EVERY topic on the page, in ONE batched query
     * (WHERE member_id = ? AND channel_id IN (...)) — the read-path generalisation with
     * no per-topic N+1. A channel absent from the map means the viewer has no state
     * (never opened the topic); the caller treats a missing watermark as 0 (all unread).
     *
     * @param  array<int, string>  $channelIds
     * @return array<string, int> channel id => last_seen_post_number
     */
    public function watermarksFor(ActorRef $memberId, array $channelIds): array
    {
        $channelIds = $this->normalizeIds($channelIds);

        if ($channelIds === [] || $memberId->id === '') {
            return [];
        }

        $rows = ForumTopicUserState::query()
            ->forMember($memberId)
            ->whereIn('channel_id', $channelIds)
            ->get(['channel_id', 'last_seen_post_number']);

        $watermarks = [];

        foreach ($rows as $row) {
            $watermarks[StoredValue::string($row->getAttribute('channel_id'))] = StoredValue::integer($row->getAttribute('last_seen_post_number'));
        }

        return $watermarks;
    }

    /**
     * The channel ids the viewer has MUTED via a topic subscription, in ONE batched
     * query — a muted topic suppresses its unread indicator on the list. Keyed as a
     * set (channel id => true). Only topic-level mutes are consulted here; category/tag
     * mutes are resolved by the later notification-delivery slice.
     *
     * @param  array<int, string>  $channelIds
     * @return array<string, bool> channel id => true
     */
    public function mutedTopicChannelIds(ActorRef $memberId, array $channelIds): array
    {
        $channelIds = $this->normalizeIds($channelIds);

        if ($channelIds === [] || $memberId->id === '') {
            return [];
        }

        $rows = ForumSubscription::query()
            ->forMember($memberId)
            ->where('target_type', ForumSubscriptionTarget::Topic->value)
            ->where('level', ForumSubscriptionLevel::Muted->value)
            ->whereIn('target_id', $channelIds)
            ->pluck('target_id');

        $muted = [];

        foreach ($rows as $channelId) {
            $muted[StoredValue::string($channelId)] = true;
        }

        return $muted;
    }

    /**
     * De-dupe and drop empty ids from a batch.
     *
     * @param  array<int, string>  $ids
     * @return array<int, string>
     */
    private function normalizeIds(array $ids): array
    {
        return array_values(array_unique(array_filter(
            $ids,
            static fn (string $id): bool => $id !== '',
        )));
    }

    /**
     * The physical name of a forum-space table, resolved from the SpaceDefinitions — the
     * SINGLE source shared with the provider, the per-space models and the side-table
     * migrations. Resolved lazily at call time so it binds after the registry is built.
     */
    private function spaceTable(string $entity): string
    {
        return resolve(SpaceDefinitions::class)
            ->get(SpaceId::from($this->forumSettings->space))
            ->table($entity);
    }

    private function spaceConnection(): Connection
    {
        return resolve(SpaceTransactions::class)->connection(SpaceId::from((resolve(SpaceDefinitions::class)->get(SpaceId::from($this->forumSettings->space)))->getId()));
    }
}
