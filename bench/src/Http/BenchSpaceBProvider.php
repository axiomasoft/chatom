<?php

declare(strict_types=1);

namespace Chatom\Bench\Http;

use Chatom\Bench\Dataset\Names;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Space;

/** The second space of the stand: same database, own table prefix — the noisy-neighbour and isolation target. */
final class BenchSpaceBProvider extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space
            ->id(Names::SPACE_B)
            ->tablePrefix(Names::SPACE_B_PREFIX)
            ->channelType('messaging');
    }
}
