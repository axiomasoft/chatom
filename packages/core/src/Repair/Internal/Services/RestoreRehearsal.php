<?php

declare(strict_types=1);

namespace Chatom\Repair\Internal\Services;

use Chatom\Spaces\Panel;
use Chatom\Spaces\PanelTransaction;
use Illuminate\Database\Connection;
use InvalidArgumentException;

/**
 * REC-RESTORE inventory on a disposable connection. Production cutover is P12.
 */
final class RestoreRehearsal
{
    /**
     * @return array{connection: string, tables: list<string>}
     */
    public function inventory(Connection $connection): array
    {
        $tables = [];

        foreach ($connection->getSchemaBuilder()->getTableListing() as $table) {
            $name = (string) $table;
            $tables[] = str_contains($name, '.') ? substr($name, strrpos($name, '.') + 1) : $name;
        }

        sort($tables);

        return [
            'connection' => (string) $connection->getName(),
            'tables' => $tables,
        ];
    }

    public function assertDisposable(Panel $panel, Connection $connection): void
    {
        $panelConnection = PanelTransaction::connection($panel)->getName();
        $name = (string) $connection->getName();

        if ($name === '' || $name === $panelConnection) {
            throw new InvalidArgumentException('restore_not_disposable');
        }
    }
}
