<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Console;

use Chatom\Forum\Internal\Services\ForumCompanionContext;
use Chatom\Forum\Ranking\Internal\Persistence\ForumRankingReadRepository;
use Chatom\Forum\Ranking\Internal\Services\RecomputeTopicScoresService;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;

/**
 * The recompute DRIVER for the topic feed ranking (plan §ranking). It is the SINGLE
 * SOURCE OF TRUTH for hot_score/top_score: no request path ever writes them — the vote
 * and new-post paths only flip needs_rerank, and this command turns dirty topics into
 * scores. Schedulable; a queued job MAY also dispatch on activity as an optimisation,
 * but correctness never depends on a running queue because this command sweeps every
 * dirty AND activity-changed topic.
 *
 * IDEMPOTENT by construction: HotScore is a pure function of (vote_score, reply_count,
 * accepted?, created_at) — all fixed at a given moment — so re-running the command
 * produces the SAME scores and re-clears the (already-clear) flag; a second immediate
 * run changes nothing new. The hot score's age term over the FIXED created_at IS the
 * time decay, so decay is applied on every recompute without a separate mutable clock,
 * which keeps it deterministic and re-runnable.
 *
 * Concurrency: each chunk is claimed under a row lock (FOR UPDATE SKIP LOCKED on
 * PostgreSQL/MySQL; a plain read on single-writer SQLite) inside its own transaction,
 * so parallel rerankers never rescore the same topic. Because recompute clears
 * needs_rerank and stamps score_updated_at past the channel's last_message_at, the
 * dirty set strictly shrinks each pass and the loop terminates.
 */
final class RerankTopicsCommand extends Command
{
    protected $signature = 'chatom:forum:rerank {--chunk=200 : Topics rescored per locked transaction}';

    protected $description = 'Recompute hot/top scores for dirty (and activity-changed) forum topics — the ranking source of truth';

    public function handle(
        ForumRankingReadRepository $reads,
        RecomputeTopicScoresService $recompute,
        ForumCompanionContext $context,
    ): int {
        $chunk = $this->chunkSize();
        $scoredAt = Date::now();
        $total = 0;

        while (true) {
            $rescored = resolve(SpaceTransactions::class)->run(SpaceId::from(($context->space())->getId()), function () use ($reads, $recompute, $chunk, $scoredAt): int {
                /** @var Collection<int, ForumTopic> $topics */
                $topics = $reads->lockDirtyChunk(limit: $chunk);

                return $recompute->recompute(topics: $topics, scoredAt: $scoredAt);
            });

            if ($rescored === 0) {
                break;
            }

            $total += $rescored;
        }

        $this->components->info("Reranked {$total} forum topic(s).");

        return self::SUCCESS;
    }

    /**
     * The per-transaction chunk size, floored at 1 so a bad --chunk cannot stall the
     * loop with a zero-row claim.
     */
    private function chunkSize(): int
    {
        $chunk = $this->option('chunk');

        if (is_numeric($chunk) && (int) $chunk >= 1) {
            return (int) $chunk;
        }

        return 200;
    }
}
