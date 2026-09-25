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
 * PRJ-PUBLIC-READ: display is derived from the mark row. Apply writes nothing.
 */
final readonly class PublicReadRebuilder implements ProjectionRebuilder
{
    public function projection(): ProjectionCode
    {
        return ProjectionCode::PublicRead;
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
        $members = $panel->table('members');
        $marks = 0;

        foreach ($ids as $channelId) {
            $marks += (int) $connection->table($members)
                ->where('channel_id', $channelId)
                ->whereNotNull('last_read_position')
                ->count();
        }

        return new RepairManifest(
            projection: ProjectionCode::PublicRead,
            panelId: $panel->getId(),
            ids: $ids,
            count: count($ids),
            drifted: 0,
            digest: RepairManifest::digestForScope($scope),
            outcome: RepairOutcome::DryRun,
            extra: ['marks' => $marks],
        );
    }

    public function applyOne(Panel $panel, string $id): void
    {
        $connection = PanelTransaction::connection($panel);
        $members = $panel->table('members');
        $exists = $connection->table($panel->table('channels'))->where('id', $id)->exists();

        if (! $exists) {
            throw new RepairRefusedException('unknown_id');
        }

        $connection->table($members)
            ->where('channel_id', $id)
            ->lockForUpdate()
            ->get(['id', 'last_read_position']);
    }
}
