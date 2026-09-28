<?php

declare(strict_types=1);

namespace Chatom\Spaces\Internal\Services;

use Chatom\Spaces\PanelRegistry;

/**
 * Resolves a physical table name for a (panel, base entity) pair by delegating
 * to the panel's own table map. A thin seam over PanelRegistry so callers
 * (migrations, models) need not hold a panel instance.
 */
final readonly class PanelTableResolver
{
    public function __construct(
        private PanelRegistry $registry,
    ) {}

    public function table(string $panel, string $base): string
    {
        return $this->registry->get($panel)->table($base);
    }
}
