<?php

declare(strict_types=1);

namespace Chatom\Repair\Internal\Services;

use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Space;
use Illuminate\Database\Connection;
use InvalidArgumentException;

/**
 * REC-RESTORE inventory on a disposable connection. Production cutover is P12.
 */
final readonly class RestoreRehearsal
{
    public function __construct(private SpaceTransactions $transactions) {}

    /**
     * @return array{connection: string, tables: list<string>}
     */
    public function inventory(Connection $connection): array
    {
        $tables = [];

        foreach ($connection->getSchemaBuilder()->getTableListing() as $table) {
            $name = $table;
            $tables[] = str_contains($name, '.') ? substr($name, (($offset = strrpos($name, '.')) === false ? 0 : $offset) + 1) : $name;
        }

        sort($tables);

        return [
            'connection' => (string) $connection->getName(),
            'tables' => $tables,
        ];
    }

    public function assertDisposable(Space $space, Connection $connection): void
    {
        $spaceConnection = $this->transactions->connection($space->spaceId())->getName();
        $name = (string) $connection->getName();

        if ($name === '' || $name === $spaceConnection) {
            throw new InvalidArgumentException('restore_not_disposable');
        }
    }
}
