<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Persistence;

use Illuminate\Database\Connection;

/** Source probe: replacing a query FROM target must update its write owner. Never executed. */
final class QueryFrom
{
    public function run(Connection $connection): void
    {
        $connection->query()->from('chatom_messages')->update(['body' => 'foreign']);
        $connection->table('chatom_forum_topics')->from('chatom_messages')->delete();
    }
}
