<?php

declare(strict_types=1);

namespace Chatom\Repair\Internal\Services;

use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Telemetry\Enums\ProjectionCode;

/**
 * Projection code → rebuilder. Companions tag extra rebuilders.
 */
final class ProjectionRepairRegistry
{
    /**
     * @var array<string, ProjectionRebuilder>
     */
    private array $rebuilders = [];

    /**
     * @param  iterable<ProjectionRebuilder>  $rebuilders
     */
    public function __construct(iterable $rebuilders)
    {
        foreach ($rebuilders as $rebuilder) {
            $this->rebuilders[$rebuilder->projection()->value] = $rebuilder;
        }
    }

    public function get(ProjectionCode $projection): ?ProjectionRebuilder
    {
        return $this->rebuilders[$projection->value] ?? null;
    }
}
