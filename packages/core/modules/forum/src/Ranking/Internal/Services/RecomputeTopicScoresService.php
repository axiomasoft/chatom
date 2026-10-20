<?php

declare(strict_types=1);

namespace Chatom\Forum\Ranking\Internal\Services;

use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Ranking\Internal\Data\TopicSignal;
use Chatom\Forum\Ranking\Internal\Persistence\ForumRankingReadRepository;
use Chatom\Forum\Ranking\Internal\Persistence\ForumRankingStoreRepository;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;

/**
 * Recompute service (plan §ranking): turns a batch of topics into their two stored
 * feed scores and persists them. It is the compute the reranker command drives; it
 * opens no transaction of its own (the command wraps each chunk) and takes no Request.
 *
 * For a batch of topics it gathers each topic's raw signal once (summed post vote
 * score + reply count, one grouped query per aggregate), evaluates the formula via
 * HotScore, and writes hot_score + top_score + score_updated_at while clearing
 * needs_rerank through the store repository. Because HotScore is a pure function of
 * (vote_score, reply_count, accepted?, created_at) — all fixed for a given moment —
 * recomputing the same topic yields the same scores, which is what makes the driving
 * command IDEMPOTENT.
 *
 * DEFERRED (noted, not built): daily-period top over forum_topic_daily_stats. top_score
 * is the all-time cumulative quality here.
 */
final readonly class RecomputeTopicScoresService
{
    public function __construct(
        private ForumRankingReadRepository $reads,
        private ForumRankingStoreRepository $store,
        private HotScore $hotScore,
    ) {}

    /**
     * Recompute and persist the scores for every topic in the batch, stamping them all
     * with the same $scoredAt so a single sweep is internally consistent. Returns the
     * number of topics rescored. An empty batch is a zero no-op.
     *
     * $current reads the vote, reply and accepted-answer signals as committed now (a rescore inside a moderation transaction).
     *
     * @param  Collection<int, ForumTopic>  $topics
     */
    public function recompute(Collection $topics, ?Carbon $scoredAt = null, bool $current = false): int
    {
        if ($topics->isEmpty()) {
            return 0;
        }

        $scoredAt ??= Date::now();

        $channelIds = $topics
            ->map(static fn (ForumTopic $topic): string => StoredValue::string($topic->getKey()))
            ->all();

        $signals = $this->reads->signalsFor(channelIds: $channelIds, current: $current);

        // An accepted answer that is deleted, pending or hidden earns no bonus (it stays accepted, so a restore
        // brings the bonus back on the next rerank).
        $visibleAccepted = array_flip($this->reads->visibleMessageIds(
            $topics
                ->map(static fn (ForumTopic $topic): ?string => $topic->accepted_message_id !== null ? StoredValue::string($topic->accepted_message_id) : null)
                ->filter()
                ->values()
                ->all(),
            current: $current,
        ));

        $rescored = 0;

        foreach ($topics as $topic) {
            $channelId = StoredValue::string($topic->getKey());

            // Every batched channel has a signal (signalsFor fills a key per id); a
            // channel with no posts/votes defaults to zero signal, so the topic still
            // gets a deterministic score.
            $signal = $signals[$channelId] ?? new TopicSignal(voteScore: 0, replyCount: 0);

            $quality = $this->hotScore->quality(
                voteScore: $signal->voteScore,
                replyCount: $signal->replyCount,
                hasAcceptedAnswer: $topic->accepted_message_id !== null && isset($visibleAccepted[StoredValue::string($topic->accepted_message_id)]),
            );

            $createdAt = $topic->created_at ?? $scoredAt;

            $this->store->storeScores(
                channelId: $channelId,
                hotScore: $this->hotScore->hot(quality: $quality, createdAt: $createdAt),
                topScore: $quality,
                scoredAt: $scoredAt,
            );

            $rescored++;
        }

        return $rescored;
    }
}
