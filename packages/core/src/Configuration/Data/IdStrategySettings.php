<?php

declare(strict_types=1);

namespace Chatom\Configuration\Data;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Schema\Enums\IdStrategy;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class IdStrategySettings
{
    public function __construct(public IdStrategy $default) {}
}
