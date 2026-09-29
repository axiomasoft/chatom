<?php

declare(strict_types=1);

namespace Chatom\Capabilities\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Capabilities\Enums\Capability;
use Chatom\Spaces\Data\SpaceId;

#[Spi(kind: Spi::CALL, since: '1.0')]
interface Capabilities
{
    public function enabled(SpaceId $space, Capability $capability): bool;

    public function requireEnabled(SpaceId $space, Capability $capability): void;
}
