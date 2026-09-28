<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Repair;

use Chatom\Forum\Votes\Internal\Models\ForumMessageVoteStat;
use Chatom\Forum\Votes\Internal\Persistence\ForumVoteReadRepository;
use Chatom\Forum\Votes\Internal\Persistence\ForumVoteStoreRepository;
use Chatom\Forum\Votes\Internal\Services\WilsonScore;
use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Repair\Data\RepairManifest;
use Chatom\Repair\Data\RepairScope;
use Chatom\Repair\Enums\RepairOutcome;
use Chatom\Repair\Exceptions\RepairRefusedException;
use Chatom\Spaces\Panel;
use Chatom\Telemetry\Enums\ProjectionCode;

/**
 * PRJ-FORUM-VOTE: recompute stats from ballots. Never toggles by summary.
 */
final readonly class ForumVoteRebuilder implements ProjectionRebuilder
{
    public function __construct(
        private ForumVoteReadRepository $reads,
        private ForumVoteStoreRepository $store,
        private WilsonScore $wilson,
    ) {}

    public function projection(): ProjectionCode
    {
        return ProjectionCode::ForumVote;
    }

    public function rebuildable(): bool
    {
        return true;
    }

    public function catchUp(): bool
    {
        return true;
    }

    public function inspect(Panel $panel, RepairScope $scope): RepairManifest
    {
        if ($panel->getId() !== (string) config('chatom-forum.panel', 'forum')) {
            return $this->wrongPanel($panel, $scope);
        }

        $ids = $scope->remainingIds();
        $drifted = 0;

        foreach ($ids as $messageId) {
            $tally = $this->reads->tally($messageId);
            $stat = ForumMessageVoteStat::query()->whereKey($messageId)->first();
            $expectedScore = $tally->score();

            if (! $stat instanceof ForumMessageVoteStat || (int) $stat->score !== $expectedScore) {
                $drifted++;
            }
        }

        return new RepairManifest(
            projection: ProjectionCode::ForumVote,
            panelId: $panel->getId(),
            ids: $ids,
            count: count($ids),
            drifted: $drifted,
            digest: RepairManifest::digestForScope($scope),
            outcome: RepairOutcome::DryRun,
        );
    }

    public function applyOne(Panel $panel, string $id): void
    {
        $this->assertPanel($panel);

        if ($id === '') {
            throw new RepairRefusedException('unknown_id');
        }

        $tally = $this->reads->tally($id);
        $this->store->upsertStats(
            messageId: $id,
            upCount: $tally->upCount,
            downCount: $tally->downCount,
            score: $tally->score(),
            wilson: $this->wilson->lowerBound(up: $tally->upCount, down: $tally->downCount),
            lastVoteAt: $tally->lastVoteAt,
        );
    }

    private function assertPanel(Panel $panel): void
    {
        if ($panel->getId() !== (string) config('chatom-forum.panel', 'forum')) {
            throw new RepairRefusedException('wrong_panel');
        }
    }

    private function wrongPanel(Panel $panel, RepairScope $scope): RepairManifest
    {
        $ids = $scope->remainingIds();

        return new RepairManifest(
            projection: $this->projection(),
            panelId: $panel->getId(),
            ids: $ids,
            count: count($ids),
            drifted: 0,
            digest: RepairManifest::digestForScope($scope),
            outcome: RepairOutcome::DryRun,
            reason: 'wrong_panel',
        );
    }
}
