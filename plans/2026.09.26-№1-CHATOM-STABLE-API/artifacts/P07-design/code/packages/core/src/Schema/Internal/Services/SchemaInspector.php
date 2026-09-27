<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Services;

use Chatom\Schema\Internal\Data\ExpectedSchema;
use Chatom\Schema\Internal\Data\SchemaObject;
use Illuminate\Database\Connection;

/**
 * Reads the actual schema of the expected tables through Laravel's schema inspection, plus named CHECK constraints
 * and triggers (PostgreSQL, MySQL) and expected functions (PostgreSQL). Read-only.
 */
final class SchemaInspector
{
    /** @return list<string> database table names of the connection's current schema */
    public function tables(Connection $connection): array
    {
        $tables = $connection->getSchemaBuilder()->getTableListing(schemaQualified: false);
        sort($tables);

        return array_values($tables);
    }

    /**
     * @param  list<string>  $tables  database table names to read (those that exist)
     * @return array<string, array{columns: list<array<string, mixed>>, indexes: list<array<string, mixed>>, foreign_keys: list<array<string, mixed>>, objects: array<string, string>}>
     */
    public function actual(Connection $connection, array $tables, ExpectedSchema $expected): array
    {
        $schema = $connection->getSchemaBuilder();
        $prefix = $connection->getTablePrefix();
        $actual = [];

        foreach ($tables as $table) {
            $local = substr($table, strlen($prefix));
            $actual[$table] = [
                'columns' => $schema->getColumns($local),
                'indexes' => $schema->getIndexes($local),
                'foreign_keys' => $schema->getForeignKeys($local),
                'objects' => $this->objects($connection, $table, $expected->tables[$table]['objects'] ?? []),
            ];
        }

        return $actual;
    }

    /**
     * @param  array<string, string>  $expectedObjects
     * @return array<string, string>
     */
    private function objects(Connection $connection, string $table, array $expectedObjects): array
    {
        $objects = [];
        $names = static fn (array $rows): array => array_map(static fn (object $row): string => (string) $row->name, $rows);

        switch ($connection->getDriverName()) {
            case 'pgsql':
                $checks = $connection->select(
                    "select c.conname as name from pg_constraint c join pg_class t on t.oid = c.conrelid join pg_namespace n on n.oid = t.relnamespace where c.contype = 'c' and t.relname = ? and n.nspname = current_schema()",
                    [$table],
                );
                $triggers = $connection->select(
                    'select g.tgname as name from pg_trigger g join pg_class t on t.oid = g.tgrelid join pg_namespace n on n.oid = t.relnamespace where not g.tgisinternal and t.relname = ? and n.nspname = current_schema()',
                    [$table],
                );

                foreach ($names($checks) as $name) {
                    $objects[$name] = SchemaObject::CHECK;
                }

                foreach ($names($triggers) as $name) {
                    $objects[$name] = SchemaObject::TRIGGER;
                }

                foreach ($expectedObjects as $name => $kind) {
                    if ($kind === SchemaObject::FUNCTION && $connection->select('select p.proname as name from pg_proc p join pg_namespace n on n.oid = p.pronamespace where p.proname = ? and n.nspname = current_schema()', [$name]) !== []) {
                        $objects[$name] = SchemaObject::FUNCTION;
                    }
                }

                break;
            case 'mysql':
                $checks = $connection->select(
                    "select constraint_name as name from information_schema.table_constraints where table_schema = database() and table_name = ? and constraint_type = 'CHECK'",
                    [$table],
                );
                $triggers = $connection->select(
                    'select trigger_name as name from information_schema.triggers where event_object_schema = database() and event_object_table = ?',
                    [$table],
                );

                foreach ($names($checks) as $name) {
                    $objects[$name] = SchemaObject::CHECK;
                }

                foreach ($names($triggers) as $name) {
                    $objects[$name] = SchemaObject::TRIGGER;
                }

                break;
        }

        ksort($objects);

        return $objects;
    }
}
