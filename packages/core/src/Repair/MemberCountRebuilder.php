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

/**
 * PRJ-MEMBER-COUNT: recount active seats. Catch-up is the live count.
 */
final readonly class MemberCountRebuilder implements ProjectionRebuilder
{
    public function projection(): ProjectionCode
    {
        return ProjectionCode::MemberCount;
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
        $channels = $panel->table('channels');
        $members = $panel->table('members');
        $drifted = 0;

        foreach ($ids as $id) {
            $stored = (int) $connection->table($channels)->where('id', $id)->value('member_count');
            $actual = (int) $connection->table($members)
                ->where('channel_id', $id)
                ->whereNull('left_at')
                ->count();

            if ($stored !== $actual) {
                $drifted++;
            }
        }

        return new RepairManifest(
            projection: ProjectionCode::MemberCount,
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
        $channels = $panel->table('channels');
        $members = $panel->table('members');

        $locked = $connection->table($channels)->where('id', $id)->lockForUpdate()->first();

        if ($locked === null) {
            throw new RepairRefusedException('unknown_id');
        }

        $actual = (int) $connection->table($members)
            ->where('channel_id', $id)
            ->whereNull('left_at')
            ->count();

        $connection->table($channels)->where('id', $id)->update(['member_count' => $actual]);
    }
}
