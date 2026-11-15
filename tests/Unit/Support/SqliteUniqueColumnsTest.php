<?php

declare(strict_types=1);

use Chatom\Support\Internal\SqliteUniqueColumns;
use Illuminate\Database\UniqueConstraintViolationException;

it('reads sqlite unique-constraint columns and ignores other drivers', function (): void {
    $sqlite = new UniqueConstraintViolationException(
        'sqlite',
        'insert into pins',
        [],
        new PDOException('SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: pins.channel_id, pins.message_id (Connection: sqlite)'),
    );
    $postgres = new UniqueConstraintViolationException(
        'pgsql',
        'insert into pins',
        [],
        new PDOException('SQLSTATE[23505]: duplicate key value violates unique constraint "pins_channel_message_unique"'),
    );

    expect(SqliteUniqueColumns::from($sqlite))->toBe(['channel_id', 'message_id'])
        ->and(SqliteUniqueColumns::from($postgres))->toBe([]);
});
