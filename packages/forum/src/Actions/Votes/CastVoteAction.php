<?php

declare(strict_types=1);

namespace Chatom\Forum\Actions\Votes;

use Chatom\Forum\Data\Votes\CastVoteCommand;
use Chatom\Forum\Data\Votes\ForumVoteProjection;
use Chatom\Forum\Data\Votes\ForumVoteTally;
use Chatom\Forum\Models\Votes\ForumMessageVote;
use Chatom\Forum\Repositories\Ranking\ForumRankingStoreRepository;
use Chatom\Forum\Repositories\Votes\ForumVoteReadRepository;
use Chatom\Forum\Repositories\Votes\ForumVoteStoreRepository;
use Chatom\Forum\Services\Votes\WilsonScore;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Casts (or clears) a single up/down vote on a forum post atomically and returns the
 * voter's per-viewer projection — the optimistic-UI truth.
 *
 * Vote semantics (kept deliberately simple and consistent):
 *   - value = +1 / -1 : SET or SWITCH the voter's ballot to that direction.
 *   - value = 0       : CLEAR the ballot (toggle-off).
 *   - re-sending the SAME value the voter already holds : CLEARS it (toggle-off), so
 *     tapping the up arrow twice removes the up-vote. This makes the vote button a
 *     pure toggle and keeps the rule "one stable vote per user, tap again to undo".
 *
 * Race-safety: the ballot is set via updateOrCreate keyed on the unique
 * (message_id, member_id) pair (NEVER a read-then-write that can double-count), so a
 * concurrent duplicate cast updates the same row. The aggregate is RECOMPUTED from the
 * vote rows in the SAME transaction (not incremented), so counters cannot drift.
 *
 * The whole sequence — ballot write + tally recompute + stats upsert — is one
 * DB::transaction; a failure rolls the ballot and the aggregate back together.
 */
final readonly class CastVoteAction
{
    public function __construct(
        private ForumVoteStoreRepository $store,
        private ForumVoteReadRepository $reads,
        private WilsonScore $wilson,
        private ForumRankingStoreRepository $ranking,
    ) {}

    public function execute(CastVoteCommand $command): ForumVoteProjection
    {
        $value = $this->normalizeValue($command->value);
        $messageId = (string) $command->message->getKey();
        $memberId = (string) $command->voter->getChatomId();
        $channelId = (string) $command->message->getAttribute('channel_id');

        return DB::transaction(function () use ($value, $messageId, $memberId, $channelId): ForumVoteProjection {
            $this->writeBallot(messageId: $messageId, memberId: $memberId, value: $value);

            $tally = $this->reads->tally($messageId);

            $this->store->upsertStats(
                messageId: $messageId,
                upCount: $tally->upCount,
                downCount: $tally->downCount,
                score: $tally->score(),
                wilson: $this->wilson->lowerBound(up: $tally->upCount, down: $tally->downCount),
                lastVoteAt: $tally->lastVoteAt,
            );

            // Dirty-flag the topic so the out-of-band reranker recomputes hot/top. This
            // NEVER writes hot_score/top_score on the vote request path — the vote gains
            // signal, the topic is marked, and chatom:forum:rerank (the source of truth)
            // does the compute. A non-forum channel is a zero-row no-op.
            $this->ranking->markDirtyByChannel($channelId);

            return $this->project(tally: $tally, messageId: $messageId, memberId: $memberId);
        });
    }

    /**
     * Apply the vote to the ballot row. value=0, or re-sending the value the voter
     * already holds, clears the ballot (toggle-off); +1/-1 sets or switches it. The
     * current-vote read is INSIDE the transaction so the toggle decision is consistent
     * with the row it then writes/deletes.
     */
    private function writeBallot(string $messageId, string $memberId, int $value): void
    {
        if ($value === ForumMessageVote::CLEAR) {
            $this->store->clearVote(messageId: $messageId, memberId: $memberId);

            return;
        }

        $current = $this->reads->myVote(messageId: $messageId, memberId: $memberId);

        if ($current === $value) {
            // Re-sending the same direction toggles the vote off.
            $this->store->clearVote(messageId: $messageId, memberId: $memberId);

            return;
        }

        $this->store->setVote(messageId: $messageId, memberId: $memberId, value: $value);
    }

    /**
     * Build the voter's per-viewer projection: their (now re-read) own vote plus the
     * shared aggregate from the recomputed tally.
     */
    private function project(ForumVoteTally $tally, string $messageId, string $memberId): ForumVoteProjection
    {
        return new ForumVoteProjection(
            myVote: $this->reads->myVote(messageId: $messageId, memberId: $memberId),
            score: $tally->score(),
            upCount: $tally->upCount,
            downCount: $tally->downCount,
        );
    }

    /**
     * Validate the signed vote value into {-1, 0, +1}. Anything else is a 422 — the
     * client sent an out-of-range vote.
     *
     * @throws ValidationException
     */
    private function normalizeValue(int $value): int
    {
        if (! in_array($value, [ForumMessageVote::UP, ForumMessageVote::DOWN, ForumMessageVote::CLEAR], strict: true)) {
            throw ValidationException::withMessages([
                'value' => ['A vote value must be 1, -1 or 0.'],
            ]);
        }

        return $value;
    }
}
