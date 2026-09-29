<?php

declare(strict_types=1);

namespace Chatom\Repair\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Repair\Data\RepairManifest;
use Chatom\Repair\Data\RepairScope;
use Chatom\Spaces\Space;
use Chatom\Telemetry\Enums\ProjectionCode;

/**
 * One PRJ-* owner. Dry-run writes nothing. Apply writes only that projection.
 */
#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
interface ProjectionRebuilder
{
    public function projection(): ProjectionCode;

    public function rebuildable(): bool;

    /**
     * When true, apply recounts from the live source instead of refusing a
     * post-manifest source change.
     */
    public function catchUp(): bool;

    public function inspect(Space $space, RepairScope $scope): RepairManifest;

    public function applyOne(Space $space, string $id): void;
}
