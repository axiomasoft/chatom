<?php

declare(strict_types=1);

namespace Chatom\Configuration\Data;

use Chatom\Attributes\Spi;
use Chatom\Schema\Enums\IdStrategy;

#[Spi(kind: Spi::CALL, since: '1.0')]
final readonly class IdStrategySettings
{
    public function __construct(public IdStrategy $default) {}
}
