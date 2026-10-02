<?php

declare(strict_types=1);

namespace Chatom\Retention\Contracts;

use Carbon\CarbonInterface;
use Chatom\Attributes\Spi;
use Chatom\Spaces\Contracts\SpaceDefinitions;

/** Prunes plugin-owned rows older than its retention window (`chatom:prune`). */
#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
interface RetentionPruner
{
    public function retentionDays(): int;

    public function prune(SpaceDefinitions $spaces, CarbonInterface $cutoff): string;
}
