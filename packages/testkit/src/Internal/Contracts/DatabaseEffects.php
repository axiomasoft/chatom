<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Contracts;

use Chatom\Testkit\Internal\Support\StoredValue;
use Illuminate\Database\Connection;

/** Snapshot all rows so unauthorized/replay checks include receipts and outbox writes. */
final class DatabaseEffects
{
    /** @return array<string, list<array<string, mixed>>> */
    public static function snapshot(Connection $connection): array
    {
        $schema = $connection->getDriverName() === 'mysql' ? $connection->getDatabaseName() : null;
        $tables = $connection->getSchemaBuilder()->getTableListing($schema, schemaQualified: false);
        sort($tables);
        $result = [];

        foreach ($tables as $table) {
            $rows = $connection->table($table)->get()->map(static fn (object $row): array => StoredValue::map(get_object_vars($row)))->values()->all();
            usort($rows, static fn (array $left, array $right): int => strcmp(json_encode($left, JSON_THROW_ON_ERROR), json_encode($right, JSON_THROW_ON_ERROR)));
            $result[$table] = $rows;
        }

        return $result;
    }
}
