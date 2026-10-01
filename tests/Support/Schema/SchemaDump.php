<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Schema;

use Chatom\Schema\Internal\Data\ExpectedSchema;
use Chatom\Schema\Internal\Services\SchemaInspector;
use Illuminate\Database\Connection;

/**
 * Normalized text dump of the tables whose name starts with a prefix: columns with type, nullability and default,
 * indexes, foreign keys and CHECK/trigger objects, sorted at every level. Two schemas are identical when the
 * strings are identical — the fresh ≡ upgraded comparison on SQLite, PostgreSQL and MySQL.
 */
final class SchemaDump
{
    public static function normalize(Connection $connection, string $prefix): string
    {
        $builder = $connection->getSchemaBuilder();
        $tables = array_values(array_filter(
            $builder->getTableListing(schemaQualified: false),
            static fn (string $table): bool => str_starts_with($table, $prefix),
        ));
        sort($tables);
        $objects = (new SchemaInspector)->actual($connection, $tables, new ExpectedSchema);
        $lines = [];

        foreach ($tables as $table) {
            $lines[] = "== {$table}";
            $columns = $builder->getColumns($table);
            usort($columns, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

            foreach ($columns as $column) {
                $lines[] = '  C '.$column['name'].':'.$column['type_name'].':'.($column['nullable'] ? 'null' : 'not null').':'.self::default($column['default'] ?? null);
            }

            $indexes = $builder->getIndexes($table);
            usort($indexes, static fn (array $a, array $b): int => strcmp((string) $a['name'], (string) $b['name']));

            foreach ($indexes as $index) {
                $name = $index['primary'] ? '(primary)' : $index['name'];
                $lines[] = '  I '.$name.'('.implode(',', $index['columns']).')'.($index['unique'] && ! $index['primary'] ? '[unique]' : '');
            }

            $foreign = array_map(
                static fn (array $key): string => '  F ('.implode(',', $key['columns']).')->'.$key['foreign_table'].'('.implode(',', $key['foreign_columns']).') delete '.$key['on_delete'].' update '.$key['on_update'],
                $builder->getForeignKeys($table),
            );
            sort($foreign);
            array_push($lines, ...$foreign);

            foreach ($objects[$table]['objects'] as $name => $object) {
                $lines[] = '  O '.$object['kind'].' '.$name.' '.preg_replace('/\s+/', ' ', $object['definition']);
            }
        }

        return implode("\n", $lines)."\n";
    }

    /** Drops every table starting with the prefix, children first, whatever the driver's foreign key rules. */
    public static function dropPrefixed(Connection $connection, string $prefix): void
    {
        $builder = $connection->getSchemaBuilder();
        $tables = array_values(array_filter($builder->getTableListing(schemaQualified: false), static fn (string $table): bool => str_starts_with($table, $prefix)));

        if ($connection->getDriverName() === 'pgsql') {
            foreach ($tables as $table) {
                $connection->statement('drop table if exists "'.$table.'" cascade');
            }

            // PostgreSQL steps also own trigger functions (the forum cycle guard); dropping tables leaves them behind.
            $functions = $connection->select('select p.proname as name from pg_proc p join pg_namespace n on n.oid = p.pronamespace where n.nspname = current_schema() and left(p.proname, ?) = ?', [strlen($prefix), $prefix]);

            foreach ($functions as $function) {
                $connection->statement('drop function if exists "'.$function->name.'" cascade');
            }

            return;
        }

        $builder->withoutForeignKeyConstraints(static function () use ($builder, $tables): void {
            foreach ($tables as $table) {
                $builder->drop($table);
            }
        });
    }

    private static function default(?string $default): string
    {
        if ($default === null) {
            return 'none';
        }

        $default = preg_replace('/::[a-z_ ]+(\[\])?/i', '', $default) ?? $default;

        return trim($default, "()'\"` ");
    }
}
