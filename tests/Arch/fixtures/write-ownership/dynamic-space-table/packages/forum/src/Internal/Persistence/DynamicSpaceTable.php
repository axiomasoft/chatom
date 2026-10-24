<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Persistence;

use Chatom\Schema\Data\SchemaSpace;
use Illuminate\Database\ConnectionInterface;

/** Source probe: a space-resolved logical name is attributed to its component, whatever physical prefix the space has. Never executed. */
final class DynamicSpaceTable
{
    private const string LOGICAL = 'messages';

    public function __construct(private readonly ConnectionInterface $connection) {}

    public function viaSpace(SchemaSpace $space): void
    {
        $this->connection->table($space->table('messages'))->where('id', 1)->update(['body' => 'x']);
        $this->connection->table($space->table(self::LOGICAL))->delete();
    }

    public function ownThroughSpace(SchemaSpace $space): void
    {
        $this->connection->table($space->table('topics'))->delete();
    }
}
