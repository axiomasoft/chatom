<?php

declare(strict_types=1);

namespace Chatom\Outbox\Internal;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Connection;

/** Owning database UTC clock, second precision (the SpaceSchema::time contract). */
final class DeliveryClock
{
    public static function now(Connection $connection): Expression
    {
        return $connection->raw(match ($connection->getDriverName()) {
            'pgsql' => "date_trunc('second', clock_timestamp() AT TIME ZONE 'UTC')",
            'mysql' => 'UTC_TIMESTAMP()',
            default => "strftime('%Y-%m-%d %H:%M:%S', 'now')",
        });
    }
}
