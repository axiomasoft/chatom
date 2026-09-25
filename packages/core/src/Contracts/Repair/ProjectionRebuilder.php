<?php

declare(strict_types=1);

namespace Chatom\Contracts\Repair;

use Chatom\Data\Repair\RepairManifest;
use Chatom\Data\Repair\RepairScope;
use Chatom\Enums\Telemetry\ProjectionCode;
use Chatom\Panels\Panel;

/**
 * One PRJ-* owner. Dry-run writes nothing. Apply writes only that projection.
 */
interface ProjectionRebuilder
{
    public function projection(): ProjectionCode;

    public function rebuildable(): bool;

    /**
     * When true, apply recounts from the live source instead of refusing a
     * post-manifest source change.
     */
    public function catchUp(): bool;

    public function inspect(Panel $panel, RepairScope $scope): RepairManifest;

    public function applyOne(Panel $panel, string $id): void;
}
