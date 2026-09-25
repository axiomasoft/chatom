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

/**
 * PRJ-* rows that doctor may checksum but apply must refuse (D25).
 */
final readonly class VerifyOnlyRebuilder implements ProjectionRebuilder
{
    public function __construct(
        private ProjectionCode $projection,
    ) {}

    public function projection(): ProjectionCode
    {
        return $this->projection;
    }

    public function rebuildable(): bool
    {
        return false;
    }

    public function catchUp(): bool
    {
        return false;
    }

    public function inspect(Panel $panel, RepairScope $scope): RepairManifest
    {
        $ids = $scope->remainingIds();

        return new RepairManifest(
            projection: $this->projection,
            panelId: $panel->getId(),
            ids: $ids,
            count: count($ids),
            drifted: 0,
            digest: RepairManifest::digestForScope($scope),
            outcome: RepairOutcome::DryRun,
            reason: 'verify_only',
        );
    }

    public function applyOne(Panel $panel, string $id): void
    {
        throw new RepairRefusedException('verify_only');
    }
}
