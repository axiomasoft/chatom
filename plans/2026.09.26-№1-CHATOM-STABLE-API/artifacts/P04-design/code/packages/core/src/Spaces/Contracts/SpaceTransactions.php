<?php

declare(strict_types=1);

namespace Chatom\Spaces\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Spaces\Data\SpaceId;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Schema\Builder;

#[Spi(kind: Spi::CALL, since: '1.0')]
interface SpaceTransactions
{
    public function run(SpaceId $space, Closure $work): mixed;
    /** Resolve space through SpaceDefinitions; never interpret its value as a connection name. */
    public function afterCommit(SpaceId $space, Closure $callback): void;
    public function connection(SpaceId $space): ConnectionInterface;
    public function schema(SpaceId $space): Builder;
}
