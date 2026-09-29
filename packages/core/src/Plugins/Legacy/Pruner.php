<?php

declare(strict_types=1);

namespace Chatom\Plugins\Legacy;

use Carbon\CarbonInterface;
use Chatom\Attributes\Spi;
use Chatom\Spaces\Contracts\SpaceDefinitions;

/** @internal Temporary seam; replaced by the plugin registrar. */
#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
interface Pruner
{
    public function retentionDays(): int;

    public function prune(SpaceDefinitions $spaces, CarbonInterface $cutoff): string;
}
