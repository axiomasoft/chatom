<?php

declare(strict_types=1);

namespace Chatom\Poll\Internal\Repair;

use Chatom\Poll\Internal\Models\PollVote;
use Chatom\Poll\Models\Internal\PollExtension;
use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Repair\Data\RepairManifest;
use Chatom\Repair\Data\RepairScope;
use Chatom\Repair\Enums\RepairOutcome;
use Chatom\Repair\Exceptions\RepairRefusedException;
use Chatom\Spaces\Space;
use Chatom\Telemetry\Enums\ProjectionCode;

/**
 * PRJ-POLL-TALLY: recompute instance data from ballots. Does not persist viewer votes.
 */
final readonly class PollTallyRebuilder implements ProjectionRebuilder
{
    public function projection(): ProjectionCode
    {
        return ProjectionCode::PollTally;
    }

    public function rebuildable(): bool
    {
        return true;
    }

    public function catchUp(): bool
    {
        return true;
    }

    public function inspect(Space $space, RepairScope $scope): RepairManifest
    {
        if ($space->getId() !== 'default') {
            $ids = $scope->remainingIds();

            return new RepairManifest(
                projection: ProjectionCode::PollTally,
                spaceId: $space->getId(),
                ids: $ids,
                count: count($ids),
                drifted: 0,
                digest: RepairManifest::digestForScope($scope),
                outcome: RepairOutcome::DryRun,
                reason: 'wrong_space',
            );
        }

        $ids = $scope->remainingIds();
        $drifted = 0;

        foreach ($ids as $instanceId) {
            $instance = PollExtension::query()->find($instanceId);

            if (! $instance instanceof PollExtension) {
                $drifted++;

                continue;
            }

            $expected = $this->aggregate($instance);
            $current = is_array($instance->data) ? $instance->data : [];

            if (($current['tallies'] ?? null) != $expected['tallies']
                || (int) ($current['totalVotes'] ?? -1) !== $expected['totalVotes']) {
                $drifted++;
            }
        }

        return new RepairManifest(
            projection: ProjectionCode::PollTally,
            spaceId: $space->getId(),
            ids: $ids,
            count: count($ids),
            drifted: $drifted,
            digest: RepairManifest::digestForScope($scope),
            outcome: RepairOutcome::DryRun,
        );
    }

    public function applyOne(Space $space, string $id): void
    {
        if ($space->getId() !== 'default') {
            throw RepairRefusedException::forMessage('wrong_space');
        }

        $instance = PollExtension::query()->whereKey($id)->lockForUpdate()->first();

        if (! $instance instanceof PollExtension) {
            throw RepairRefusedException::forMessage('unknown_id');
        }

        $aggregate = $this->aggregate($instance);
        $current = is_array($instance->data) ? $instance->data : [];

        if (($current['closed'] ?? false) === true) {
            $aggregate['closed'] = true;
        }

        $instance->forceFill(['data' => $aggregate])->save();
    }

    /**
     * @return array{tallies: array<string, int>, totalVotes: int}
     */
    private function aggregate(PollExtension $instance): array
    {
        $counts = PollVote::query()
            ->where('poll_instance_id', (string) $instance->getKey())
            ->selectRaw('option_id, COUNT(*) as aggregate')
            ->groupBy('option_id')
            ->pluck('aggregate', 'option_id');

        $optionIds = array_keys(is_array($instance->data['tallies'] ?? null) ? $instance->data['tallies'] : []);
        $optionIds = array_values(array_unique([...$optionIds, ...$counts->keys()->all()]));
        $tallies = [];
        $totalVotes = 0;

        foreach ($optionIds as $optionId) {
            $count = (int) $counts->get((string) $optionId, 0);
            $tallies[(string) $optionId] = $count;
            $totalVotes += $count;
        }

        return [
            'tallies' => $tallies,
            'totalVotes' => $totalVotes,
        ];
    }
}
