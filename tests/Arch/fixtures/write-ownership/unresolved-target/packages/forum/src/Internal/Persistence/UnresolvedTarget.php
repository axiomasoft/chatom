<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Persistence;

use Illuminate\Database\ConnectionInterface;

/** Source probe: a target no static rule resolves must not disappear from the report. Never executed. */
final class UnresolvedTarget
{
    public function __construct(private readonly ConnectionInterface $connection) {}

    public function write(string $table): void
    {
        $this->connection->table($table)->where('id', 1)->update(['x' => 1]);
        $this->connection->statement('UPDATE '.$table.' SET x = 1');
        $this->connection->unprepared($this->sql());
    }

    private function sql(): string
    {
        return 'DELETE FROM chatom_messages';
    }
}
