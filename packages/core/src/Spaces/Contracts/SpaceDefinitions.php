<?php

declare(strict_types=1);

namespace Chatom\Spaces\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;

#[Spi(kind: SpiKind::Call, since: '1.0')]
interface SpaceDefinitions
{
    public function get(SpaceId $space): Space;

    public function has(SpaceId $space): bool;

    /** @return list<Space> */
    public function all(): array;

    public function default(): Space;
}
