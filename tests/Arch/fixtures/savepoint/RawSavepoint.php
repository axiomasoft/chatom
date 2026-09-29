<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Fixtures\Savepoint;

function rawSavepoint(object $connection): void
{
    $connection->statement('SAVEPOINT unmanaged_work');
}
