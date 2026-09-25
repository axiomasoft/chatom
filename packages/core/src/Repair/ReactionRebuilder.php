<?php

declare(strict_types=1);

namespace Chatom\Repair;

use Chatom\Contracts\Repair\ProjectionRebuilder;
use Chatom\Data\Repair\RepairManifest;
use Chatom\Data\Repair\RepairScope;
use Chatom\Enums\Repair\RepairOutcome;
use Chatom\Enums\Telemetry\ProjectionCode;
use Chatom\Exceptions\RepairRefusedException;
use Chatom\Panels\Panel;
use Chatom\Support\PanelTransaction;
use Illuminate\Support\Facades\DB;

/**
 * PRJ-REACTION: regroup reaction rows by emoji onto messages.reaction_summary.
 */
final readonly class ReactionRebuilder implements ProjectionRebuilder
{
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

    public function inspect(Panel $panel, RepairScope $scope): RepairManifest
    {
        $ids = $scope->remainingIds();
        $connection = PanelTransaction::connection($panel);
        $messages = $panel->table('messages');
        $drifted = 0;

        foreach ($ids as $id) {
            $stored = $connection->table($messages)->where('id', $id)->value('reaction_summary');
            $expected = $this->summary($panel, $id);
            $storedList = $this->decode($stored);

            if ($storedList != $expected) {
                $drifted++;
            }
        }

        return new RepairManifest(
            projection: ProjectionCode::Reaction,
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
        $connection = PanelTransaction::connection($panel);
        $messages = $panel->table('messages');
        $locked = $connection->table($messages)->where('id', $id)->lockForUpdate()->first();

        if ($locked === null) {
            throw new RepairRefusedException('unknown_id');
        }

        $summary = $this->summary($panel, $id);

        $connection->table($messages)->where('id', $id)->update([
            'reaction_summary' => $summary === [] ? null : json_encode($summary, JSON_THROW_ON_ERROR),
        ]);
    }

    /**
     * @return array<string, int>
     */
    private function summary(Panel $panel, string $messageId): array
    {
        $reactions = $panel->table('reactions');

        return PanelTransaction::connection($panel)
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
