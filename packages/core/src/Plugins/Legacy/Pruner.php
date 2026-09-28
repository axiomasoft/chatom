<?php

declare(strict_types=1);

namespace Chatom\Plugins\Legacy;

use Carbon\CarbonInterface;
use Chatom\Spaces\SpaceRegistry;

/** @internal Temporary seam; replaced by the plugin registrar. */
interface Pruner
{
    public function retentionDays(): int;

    public function prune(SpaceRegistry $spaces, CarbonInterface $cutoff): string;
}
