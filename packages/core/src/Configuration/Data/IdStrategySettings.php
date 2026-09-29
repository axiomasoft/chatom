<?php

declare(strict_types=1);

namespace Chatom\Configuration\Data;

use Chatom\Attributes\Spi;
use Chatom\Schema\Contracts\IdStrategy;

#[Spi(kind: Spi::CALL, since: '1.0')]
final readonly class IdStrategySettings
{
    /**
     * @param  array<string, class-string<IdStrategy>>  $strategies
     */
    public function __construct(
        public string $default,
        public array $strategies,
    ) {}

}
