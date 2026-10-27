<?php

declare(strict_types=1);

use Chatom\Spaces\Internal\Services\ConnectionWork;
use Illuminate\Database\ConnectionInterface;

it('keeps the resolved connection, callback, result and explicit retry budget', function (): void {
    $connection = Mockery::mock(ConnectionInterface::class);
    $work = static fn (): string => 'committed';
    $connection->expects('transaction')->with($work, 3)->andReturnUsing(static fn (Closure $callback): string => $callback());

    expect(ConnectionWork::run($connection, $work, attempts: 3))->toBe('committed');
});
