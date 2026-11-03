<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Schema;

use Chatom\Schema\Internal\Data\ExpectedSchema;
use Chatom\Schema\Internal\Services\SchemaInspector;
use Illuminate\Database\Connection;

/**
 * Deterministic catalog dump of the tables whose name starts with a prefix: full column shapes, indexes,
 * constraints, triggers and functions, including modifiers the repair proof deliberately does not support.
 * Equal strings mean equal catalog shapes for the fresh ≡ upgraded comparison on SQLite, PostgreSQL and MySQL.
 */
final class SchemaDump
{
    public static function normalize(Connection $connection, string $prefix): string
    {
        $builder = $connection->getSchemaBuilder();
        $tables = array_values(array_filter(
            (new SchemaInspector)->tables($connection),
            static fn (string $table): bool => str_starts_with($table, $prefix),
        ));
        sort($tables);
        $objects = (new SchemaInspector)->actual($connection, $tables, new ExpectedSchema);
        $lines = [];

        foreach ($tables as $table) {
            $local = substr($table, strlen($connection->getTablePrefix()));
            $lines[] = "== {$table}";
            $columns = $objects[$table]['columns'];
            usort($columns, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

            foreach ($columns as $column) {
                $lines[] = '  C '.$column['name'].' '.json_encode($column, JSON_THROW_ON_ERROR);
            }

            $indexes = $builder->getIndexes($local);
            usort($indexes, static fn (array $a, array $b): int => strcmp((string) $a['name'], (string) $b['name']));

            foreach ($indexes as $index) {
                $name = $index['primary'] ? '(primary)' : $index['name'];
                $lines[] = '  I '.$name.'('.implode(',', $index['columns']).')'.($index['unique'] && ! $index['primary'] ? '[unique]' : '');
            }

            $foreign = array_map(
                static fn (array $key): string => '  F ('.implode(',', $key['columns']).')->'.$key['foreign_table'].'('.implode(',', $key['foreign_columns']).') delete '.$key['on_delete'].' update '.$key['on_update'],
                $builder->getForeignKeys($local),
            );
            sort($foreign);
            array_push($lines, ...$foreign);

            foreach ($objects[$table]['objects'] as $name => $object) {
                $lines[] = '  O '.$object['kind'].' '.$name.' '.json_encode($object, JSON_THROW_ON_ERROR);
            }

            array_push($lines, ...self::catalog($connection, $table));
        }

        if ($connection->getDriverName() === 'pgsql') {
            $functions = $connection->select('select p.proname as name, pg_get_functiondef(p.oid) as definition from pg_proc p join pg_namespace n on n.oid = p.pronamespace where n.nspname = current_schema() and left(p.proname, ?) = ? order by p.proname, pg_get_function_identity_arguments(p.oid)', [strlen($prefix), $prefix]);

            foreach ($functions as $function) {
                $lines[] = '  FUNCTION '.json_encode($function, JSON_THROW_ON_ERROR);
            }
        }

        return implode("\n", $lines)."\n";
    }

    /** Drops every table starting with the prefix, children first, whatever the driver's foreign key rules. */
    public static function dropPrefixed(Connection $connection, string $prefix): void
    {
        $builder = $connection->getSchemaBuilder();
        $tables = array_values(array_filter((new SchemaInspector)->tables($connection), static fn (string $table): bool => str_starts_with($table, $prefix)));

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

        $builder->withoutForeignKeyConstraints(static function () use ($builder, $tables, $connection): void {
            foreach ($tables as $table) {
                $builder->drop(substr($table, strlen($connection->getTablePrefix())));
            }
        });
    }

    /** @return list<string> full catalog definitions, independently of doctor/repair's supported equivalences */
    private static function catalog(Connection $connection, string $table): array
    {
        $rows = match ($connection->getDriverName()) {
            'pgsql' => [
                ...$connection->select('select i.relname as name, pg_get_indexdef(i.oid) as definition from pg_index x join pg_class i on i.oid = x.indexrelid join pg_class t on t.oid = x.indrelid join pg_namespace n on n.oid = t.relnamespace where t.relname = ? and n.nspname = current_schema() order by i.relname', [$table]),
                ...$connection->select("select c.conname as name, pg_get_constraintdef(c.oid) as definition, c.convalidated as validated, c.conislocal as is_local, c.coninhcount as inherited from pg_constraint c join pg_class t on t.oid = c.conrelid join pg_namespace n on n.oid = t.relnamespace where t.relname = ? and n.nspname = current_schema() and c.contype <> 'n' order by c.conname", [$table]),
                ...$connection->select('select g.tgname as name, pg_get_triggerdef(g.oid) as definition, g.tgenabled as enabled from pg_trigger g join pg_class t on t.oid = g.tgrelid join pg_namespace n on n.oid = t.relnamespace where not g.tgisinternal and t.relname = ? and n.nspname = current_schema() order by g.tgname', [$table]),
            ],
            'mysql' => [
                ...$connection->select('show create table '.$connection->getSchemaGrammar()->wrap($table)),
                ...$connection->select('select trigger_name, event_manipulation, action_order, action_statement, action_orientation, action_timing, sql_mode, definer, character_set_client, collation_connection, database_collation from information_schema.triggers where event_object_schema = database() and event_object_table = ? order by trigger_name', [$table]),
            ],
            default => $connection->select('select type, name, sql from sqlite_master where tbl_name = ? and sql is not null order by type, name', [$table]),
        };

        return array_map(static fn (object $row): string => '  D '.json_encode($row, JSON_THROW_ON_ERROR), $rows);
    }
}
