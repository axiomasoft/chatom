<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal;

use Illuminate\Database\ConnectionInterface;

/** N6: a module queries a table another module owns. */
final class InjectedForeignTable
{
    public function polls(ConnectionInterface $db): int
    {
        return $db->table('polls')->count();
    }
}
