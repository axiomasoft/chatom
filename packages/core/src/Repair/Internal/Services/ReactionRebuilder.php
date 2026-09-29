<?php

declare(strict_types=1);

namespace Chatom\Repair\Internal\Services;

use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Repair\Data\RepairManifest;
use Chatom\Repair\Data\RepairScope;
use Chatom\Repair\Enums\RepairOutcome;
use Chatom\Repair\Exceptions\RepairRefusedException;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Space;
use Chatom\Telemetry\Enums\ProjectionCode;
use Illuminate\Support\Facades\DB;

/**
 * PRJ-REACTION: regroup reaction rows by emoji onto messages.reaction_summary.
 */
final readonly class ReactionRebuilder implements ProjectionRebuilder
{
    public function __construct(private SpaceTransactions $transactions) {}

    public function projection(): ProjectionCode
    {
        return ProjectionCode::Reaction;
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
        $ids = $scope->remainingIds();
        $connection = $this->transactions->connection($space->spaceId());
        $messages = $space->table('messages');
        $drifted = 0;

        foreach ($ids as $id) {
            $stored = $connection->table($messages)->where('id', $id)->value('reaction_summary');
            $expected = $this->summary($space, $id);
            $storedList = $this->decode($stored);

            if ($storedList != $expected) {
                $drifted++;
            }
        }

        return new RepairManifest(
            projection: ProjectionCode::Reaction,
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
        $connection = $this->transactions->connection($space->spaceId());
        $messages = $space->table('messages');
        $locked = $connection->table($messages)->where('id', $id)->lockForUpdate()->first();

        if ($locked === null) {
            throw RepairRefusedException::forMessage('unknown_id');
        }

        $summary = $this->summary($space, $id);

        $connection->table($messages)->where('id', $id)->update([
            'reaction_summary' => $summary === [] ? null : json_encode($summary, JSON_THROW_ON_ERROR),
        ]);
    }

    /**
     * @return array<string, int>
     */
    private function summary(Space $space, string $messageId): array
    {
        $reactions = $space->table('reactions');

        return $this->transactions->connection($space->spaceId())
            ->table($reactions)
            ->where('message_id', $messageId)
            ->select('emoji', DB::raw('count(*) as aggregate'))
            ->groupBy('emoji')
            ->pluck('aggregate', 'emoji')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();
    }

    /**
     * @return array<string, int>
     */
    private function decode(mixed $stored): array
    {
        if ($stored === null || $stored === '') {
            return [];
        }

        if (is_array($stored)) {
            return array_map(static fn (mixed $count): int => (int) $count, $stored);
        }

        if (! is_string($stored)) {
            return [];
        }

        $decoded = json_decode($stored, true);

        return is_array($decoded)
            ? array_map(static fn (mixed $count): int => (int) $count, $decoded)
            : [];
    }
}
