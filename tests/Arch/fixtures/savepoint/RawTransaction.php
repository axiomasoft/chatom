<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Fixtures\Savepoint;

function rawTransaction(object $connection): void
{
    $connection->transaction(static fn (): bool => true);
}
