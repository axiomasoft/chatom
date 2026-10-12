<?php

declare(strict_types=1);

namespace Chatom\Forum\Votes\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Forum\Internal\Services\ForumActorGuard;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Ranking\Internal\Persistence\ForumRankingStoreRepository;
use Chatom\Forum\Votes\Internal\Data\CastVoteCommand;
use Chatom\Forum\Votes\Internal\Data\ForumVoteProjection;
use Chatom\Forum\Votes\Internal\Data\ForumVoteTally;
use Chatom\Forum\Votes\Internal\Models\ForumMessageVote;
use Chatom\Forum\Votes\Internal\Models\ForumMessageVoteStat;
use Chatom\Forum\Votes\Internal\Persistence\ForumVoteReadRepository;
use Chatom\Forum\Votes\Internal\Persistence\ForumVoteStoreRepository;
use Chatom\Forum\Votes\Internal\Services\WilsonScore;
use Chatom\Messages\MessageVisibility;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Illuminate\Validation\ValidationException;

/**
 * forum.cast-vote / Persist: casts (or clears) a single up/down vote on a forum post and leaves the voter's per-viewer
 * projection — the optimistic-UI truth — on the blackboard.
 *
 * Vote semantics (kept deliberately simple and consistent):
 *   - value = +1 / -1 : SET or SWITCH the voter's ballot to that direction.
 *   - value = 0       : CLEAR the ballot (toggle-off).
 *   - re-sending the SAME value is unchanged, so a retried request cannot undo a vote.
 *
 * Race-safety: the ballot is set via updateOrCreate keyed on the unique (message_id, member_id) pair (NEVER a
 * read-then-write that can double-count), so a concurrent duplicate cast updates the same row. The aggregate is
 * RECOMPUTED from the vote rows in the SAME transaction (not incremented), so counters cannot drift.
 *
 * The ballot write + tally recompute + stats upsert run in the operation's one transaction; a failure rolls both back.
 */
final readonly class PersistCastVote implements Stage
{
    public function __construct(
        private ForumVoteStoreRepository $store,
        private ForumVoteReadRepository $reads,
        private WilsonScore $wilson,
        private ForumRankingStoreRepository $ranking,
        private ActorDirectory $actors,
        private SpaceTransactions $transactions,
        private ForumActorGuard $guard,
    ) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();
        assert($command instanceof CastVoteCommand);

        $this->transactions->assertSame($context->space(), $command->message);
        // Again right before the write by the post's key: no stage after Reauthorize retargets the vote.
        $this->guard->assertInChannel($context, $command->message, 'channel_id', $command->channel);
        // The post is locked and re-read here: a delete or hide since the route resolved it ends the vote as a 404.
        $this->guard->lockShownPost($command->message, MessageVisibility::stream());
        $value = $this->normalizeValue($command->value);
        $messageId = StoredValue::string($command->message->getKey());
        $memberId = $this->actors->refOf($command->voter);
        $channelId = StoredValue::string($command->channel->getKey());

        ForumMessageVoteStat::query()->firstOrCreate(['message_id' => $messageId]);
        ForumMessageVoteStat::query()->whereKey($messageId)->lockForUpdate()->first();

        if ($this->reads->myVote(messageId: $messageId, memberId: $memberId) === $value) {
            $context->markUnchanged();
            $context->put($this->project(tally: $this->reads->tally($messageId), messageId: $messageId, memberId: $memberId));

            return;
        }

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

        // Dirty-flag the topic so the out-of-band reranker recomputes hot/top. This NEVER writes hot_score/top_score
        // on the vote request path — the vote gains signal, the topic is marked, and chatom:forum:rerank (the source
        // of truth) does the compute. A non-forum channel is a zero-row no-op.
        $this->ranking->markDirtyByChannel($channelId);

        $context->put($this->project(tally: $tally, messageId: $messageId, memberId: $memberId));
    }

    /**
     * Apply the desired ballot. value=0 clears it; +1/-1 sets or switches it. The desired-state check is inside the
     * transaction after locking the stat row.
     */
    private function writeBallot(string $messageId, ActorRef $memberId, int $value): void
    {
        if ($value === ForumMessageVote::CLEAR) {
            $this->store->clearVote(messageId: $messageId, memberId: $memberId);

            return;
        }

        $this->store->setVote(messageId: $messageId, memberId: $memberId, value: $value);
    }

    /**
     * Build the voter's per-viewer projection: their (now re-read) own vote plus the shared aggregate from the
     * recomputed tally.
     */
    private function project(ForumVoteTally $tally, string $messageId, ActorRef $memberId): ForumVoteProjection
    {
        return new ForumVoteProjection(
            myVote: $this->reads->myVote(messageId: $messageId, memberId: $memberId),
            score: $tally->score(),
            upCount: $tally->upCount,
            downCount: $tally->downCount,
        );
    }

    /**
     * Validate the signed vote value into {-1, 0, +1}. Anything else is a 422 — the client sent an out-of-range vote.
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
