<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Persistence;

use Chatom\Spaces\Space;
use Illuminate\Database\Connection;

/** Source probe: all possible helper returns participate in ownership, including the third branch. Never executed. */
final class HelperAlternatives
{
    public function run(Connection $connection, Space $space, int $choice): void
    {
        $connection->table(self::target($space, $choice))->delete();
    }

    private static function target(Space $space, int $choice): string
    {
        if ($choice === 1) {
            return $space->table('topics');
        }

        if ($choice === 2) {
            return $space->table('topics');
        }

        return $space->table('messages');
    }
}
