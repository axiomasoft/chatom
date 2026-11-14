<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Persistence;

use Chatom\Spaces\Space;
use Illuminate\Database\Connection;

/** Source probe: a space-resolved joined table is a read of that owner. Never executed. */
final class SpaceJoin
{
    public function count(Connection $connection, Space $space): int
    {
        return $connection->table($space->table('topics'))->join($space->table('channels'), 'channels.id', '=', 'topics.channel_id')->count();
    }
}
