<?php

declare(strict_types=1);

namespace Chatom\Forum\Ranking\Internal\Persistence;

use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Ranking\Internal\Data\TopicSignal;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Votes\Internal\Models\ForumMessageVoteStat;
use Chatom\Messages\MessageVisibility;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Collection;

/**
 * Read side of the topic ranking recompute: gathers, for a batch of topic channels,
 * the raw signal the HotScore evaluator turns into stored scores — the summed post
 * vote score and the reply count. Opens no transactions and performs no mutations; it
 * runs inside the reranker's per-chunk read and hands plain signal DTOs back.
 *
 * The two aggregates are batched by channel_id (one grouped query each, no per-topic
 * N+1). Vote score is the sum over a topic's posts of forum_message_vote_stats.score
 * (up − down); reply count is the topic's post count minus the OP. Both read the
 * FORUM space's message table (forum_messages) via the per-space ForumMessage model,
 * never the default messenger.
 */
final readonly class ForumRankingReadRepository
{
    public function __construct(private ForumSettings $forumSettings) {}

    /**
     * A locked chunk of topics the reranker must recompute: those flagged needs_rerank
     * OR whose activity moved on after their last scoring (the scopeNeedsRerank clause).
     * MUST run inside a transaction — the rows are row-locked so two concurrent
     * rerankers never rescore the same topic.
     *
     * Locking degrades by driver: PostgreSQL/MySQL take FOR UPDATE SKIP LOCKED so a
     * second worker skips already-claimed rows instead of blocking; SQLite (no
     * SKIP LOCKED, single-writer) falls back to a plain ordered read — correct, just
     * not concurrent. The activity clause joins the channels table for last_message_at
     * (a real column), and the select is pinned to the topics columns so the join never
     * bleeds into hydration.
     *
     * @return Collection<int, ForumTopic>
     */
    public function lockDirtyChunk(int $limit): Collection
    {
        $topics = (new ForumTopic)->getTable();
        $channels = $this->spaceTable('channels');

        $query = ForumTopic::query()
            ->select("{$topics}.*")
            ->join($channels, "{$channels}.id", '=', "{$topics}.channel_id")
            ->needsRerank(channelsTable: $channels)
            ->orderBy("{$topics}.channel_id")
            ->limit($limit);

        $driver = (new ForumTopic)->getConnection()->getDriverName();

        if ($driver === 'pgsql' || $driver === 'mysql') {
            // FOR UPDATE SKIP LOCKED: claim unlocked dirty rows, skip ones another
            // worker already holds (no blocking). SQLite has no SKIP LOCKED and is a
            // single writer, so it degrades to a plain ordered read below.
            $query->lock('FOR UPDATE SKIP LOCKED');
        }

        /** @var Collection<int, ForumTopic> $result */
        $result = $query->get();

        return $result;
    }

    /**
     * The raw ranking signal for each of the given topic channel ids, keyed by
     * channel id. A channel with no matching row defaults to zero signal (the caller
     * still writes a deterministic score for it). $current reads the vote stats with a lock, as committed now: a
     * rescore inside a hide or restore transaction (which holds the channel row every vote also locks) must not answer
     * from the snapshot of a transaction the host opened before a vote committed (MySQL repeatable read).
     *
     * @param  array<int, string>  $channelIds
     * @return array<string, TopicSignal>
     */
    public function signalsFor(array $channelIds, bool $current = false): array
    {
        $channelIds = array_values(array_unique(array_filter(
            $channelIds,
            static fn (string $id): bool => $id !== '',
        )));

        if ($channelIds === []) {
            return [];
        }

        $voteScores = $current ? $this->currentVoteScoreByChannel(channelIds: $channelIds) : $this->voteScoreByChannel(channelIds: $channelIds);
        $replyCounts = $current ? $this->currentReplyCountByChannel(channelIds: $channelIds) : $this->replyCountByChannel(channelIds: $channelIds);

        $signals = [];

        foreach ($channelIds as $channelId) {
            $signals[$channelId] = new TopicSignal(
                voteScore: $voteScores[$channelId] ?? 0,
                replyCount: $replyCounts[$channelId] ?? 0,
            );
        }

        return $signals;
    }

    /**
     * Which of $messageIds are visible posts (not deleted, pending or hidden) — the accepted
     * answers that may still count towards a topic's score.
     *
     * $current reads them as committed now (a locked read, see currentVoteScoreByChannel()).
     *
     * @param  array<int, string>  $messageIds
     * @return array<int, string>
     */
    public function visibleMessageIds(array $messageIds, bool $current = false): array
    {
        $message = new ForumMessage;
        $messageIds = array_values(array_filter(array_unique($messageIds), $message->acceptsChatomKey(...)));

        if ($messageIds === []) {
            return [];
        }

        $visible = [];

        $query = $this->spaceConnection()->table($this->spaceTable('messages'))->whereIn('id', $messageIds);
        MessageVisibility::stream()->constrain($query);

        if ($current) {
            $query->sharedLock();
        }

        foreach ($query->pluck('id') as $id) {
            $visible[] = StoredValue::string($id);
        }

        return $visible;
    }

    /**
     * voteScoreByChannel() from the stat rows read with a shared lock and summed here: PostgreSQL takes no row lock
     * together with GROUP BY, and a locked read is the only one MySQL answers as committed now inside an older snapshot.
     *
     * @param  array<int, string>  $channelIds
     * @return array<string, int>
     */
    private function currentVoteScoreByChannel(array $channelIds): array
    {
        $messages = $this->spaceTable('messages');
        $stats = (new ForumMessageVoteStat)->getTable();

        $query = ForumMessageVoteStat::query()
            ->join($messages, "{$messages}.id", '=', "{$stats}.message_id")
            ->whereIn("{$messages}.channel_id", $channelIds);
        MessageVisibility::stream()->constrain($query, $messages);
        $rows = $query->toBase()
            ->select("{$messages}.channel_id as channel_id", "{$stats}.score as score")
            ->sharedLock()
            ->get();

        $scores = [];

        foreach ($rows as $row) {
            $channelId = StoredValue::string($row->channel_id);
            $scores[$channelId] = ($scores[$channelId] ?? 0) + StoredValue::integer($row->score);
        }

        return $scores;
    }

    /**
     * replyCountByChannel() from the visible posts read with a shared lock and counted here, for the same reason as
     * currentVoteScoreByChannel(): a reply committed after the host's snapshot must not be missed while the rescore
     * clears needs_rerank.
     *
     * @param  array<int, string>  $channelIds
     * @return array<string, int>
     */
    private function currentReplyCountByChannel(array $channelIds): array
    {
        $query = $this->spaceConnection()->table($this->spaceTable('messages'))->whereIn('channel_id', $channelIds);
        MessageVisibility::stream()->constrain($query);
        $posts = [];

        foreach ($query->select('channel_id')->sharedLock()->pluck('channel_id') as $channelId) {
            $key = StoredValue::string($channelId);
            $posts[$key] = ($posts[$key] ?? 0) + 1;
        }

        return array_map(static fn (int $postCount): int => max($postCount - 1, 0), $posts);
    }

    /**
     * Sum of forum_message_vote_stats.score across every visible post of each channel, keyed
     * by channel id. Joins the vote-stats side table to the forum messages so the sum
     * covers only posts that belong to the batch's channels.
     *
     * @param  array<int, string>  $channelIds
     * @return array<string, int>
     */
    private function voteScoreByChannel(array $channelIds): array
    {
        $messages = $this->spaceTable('messages');
        $stats = (new ForumMessageVoteStat)->getTable();

        $query = ForumMessageVoteStat::query()
            ->join($messages, "{$messages}.id", '=', "{$stats}.message_id")
            ->whereIn("{$messages}.channel_id", $channelIds);
        MessageVisibility::stream()->constrain($query, $messages);
        $rows = $query
            ->groupBy("{$messages}.channel_id")
            ->toBase()
            ->select("{$messages}.channel_id as channel_id")
            ->selectRaw('SUM(score) as vote_score')
            ->pluck('vote_score', 'channel_id');

        $scores = [];

        foreach ($rows as $channelId => $voteScore) {
            $scores[(string) $channelId] = StoredValue::integer($voteScore);
        }

        return $scores;
    }

    /**
     * Reply count per channel = the channel's post count minus the OP (floored at 0),
     * keyed by channel id. Counted from the forum messages table so it matches the
     * flat post stream the topic renders.
     *
     * @param  array<int, string>  $channelIds
     * @return array<string, int>
     */
    private function replyCountByChannel(array $channelIds): array
    {
        $query = $this->spaceConnection()->table($this->spaceTable('messages'))->whereIn('channel_id', $channelIds);
        MessageVisibility::stream()->constrain($query);
        $rows = $query
            ->groupBy('channel_id')
            ->selectRaw('channel_id, COUNT(*) as post_count')
            ->pluck('post_count', 'channel_id');

        $counts = [];

        foreach ($rows as $channelId => $postCount) {
            $counts[(string) $channelId] = max(StoredValue::integer($postCount) - 1, 0);
        }

        return $counts;
    }

    /**
     * The physical name of a forum-space table (channels|messages), resolved from the
     * SpaceDefinitions — the SINGLE source shared with the provider, the per-space models
     * and the side-table migrations — so a renamed forum space re-points every read.
     * Resolved lazily at call time (never at construction) so it binds after the
     * registry is built.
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
