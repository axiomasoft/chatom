<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Persistence;

use Chatom\Spaces\Space;
use Illuminate\Database\Connection;

/** Source probe: a helper return is resolved from code and arguments, not trusted by name. Never executed. */
final class HelperSpaceTable
{
    public function count(Connection $connection, Space $space): int
    {
        return $connection->table(self::physical($space, table: 'messages'))->count();
    }

    private static function physical(Space $space, string $table = 'topics'): string
    {
        return $space->table($table);
    }
}
