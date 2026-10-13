<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Api\Spaces\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Closure;
use Illuminate\Database\ConnectionInterface;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface SpaceTransactions
{
    /** @template R @param Closure(): R $work @return R */
    public function run(string $space, Closure $work): mixed;

    public function connection(string $space): ConnectionInterface;
}
