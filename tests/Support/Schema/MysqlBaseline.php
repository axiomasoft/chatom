<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Schema;

use Illuminate\Database\Connection;
use Throwable;

/**
 * The state `migrate:fresh` leaves on a MySQL database, remembered once per process so it can be put back cheaply.
 *
 * MySQL commits DDL implicitly: a RefreshDatabase test that creates or drops a table cannot be rolled back, so Laravel
 * forgets the migrated state and the next test pays a full `migrate:fresh` (seconds). Putting the database back means
 * dropping the tables the test added, truncating those it touched and restoring the rows the baseline itself holds
 * (the migration journal, the space state). Anything that does not match the remembered baseline, such as an altered
 * table, a changed trigger or a missing one, is reported as not restorable and the caller migrates from scratch.
 */
final class MysqlBaseline
{
    private const ROWS_CHUNK = 200;

    /** @var array<string, array{creates: array<string, string>, counters: array<string, ?int>, rows: array<string, list<array<string, mixed>>>, checksums: array<string, ?int>, triggers: string}> */
    private static array $snapshots = [];

    public static function remember(Connection $db, string $fingerprint): void
    {
        $key = self::key($db, $fingerprint);

        if (isset(self::$snapshots[$key])) {
            return;
        }

        $tables = self::tables($db);
        $names = array_keys($tables);
        $rows = [];
        $checksums = [];

        foreach (self::nonEmpty($db, $names) as $name) {
            $rows[$name] = array_map(static fn (object $row): array => (array) $row, $db->table($name)->get()->all());
            $checksums[$name] = self::checksum($db, $name);
        }

        self::$snapshots[$key] = [
            'creates' => self::creates($db, $names),
            'counters' => array_map(static fn (array $table): ?int => $table['counter'], $tables),
            'rows' => $rows,
            'checksums' => $checksums,
            'triggers' => self::triggers($db),
        ];
    }

    /** True when the database is back at the remembered baseline; false when it is not known or has drifted. */
    public static function restore(Connection $db, string $fingerprint): bool
    {
        $snapshot = self::$snapshots[self::key($db, $fingerprint)] ?? null;

        if ($snapshot === null) {
            return false;
        }

        $db->statement('set foreign_key_checks = 0');

        try {
            try {
                $db->statement('set session information_schema_stats_expiry = 0');
            } catch (Throwable) {
                // MariaDB and old MySQL do not cache these statistics.
            }

            $tables = self::tables($db);

            foreach ($tables as $name => $table) {
                if (isset($snapshot['creates'][$name])) {
                    continue;
                }

                if ($table['type'] !== 'BASE TABLE') {
                    return false;
                }

                $db->statement('drop table '.self::quote($name));
                unset($tables[$name]);
            }

            if (array_diff_key($snapshot['creates'], $tables) !== []) {
                return false;
            }

            if (self::creates($db, array_keys($tables)) !== $snapshot['creates'] || self::triggers($db) !== $snapshot['triggers']) {
                return false;
            }

            $nonEmpty = array_flip(self::nonEmpty($db, array_keys($tables)));

            foreach ($tables as $name => $table) {
                if (isset($snapshot['rows'][$name])) {
                    if (self::checksum($db, $name) !== $snapshot['checksums'][$name]) {
                        $db->statement('truncate table '.self::quote($name));

                        foreach (array_chunk($snapshot['rows'][$name], self::ROWS_CHUNK) as $chunk) {
                            $db->table($name)->insert($chunk);
                        }
                    }
                } elseif (isset($nonEmpty[$name]) || $table['counter'] !== $snapshot['counters'][$name]) {
                    $db->statement('truncate table '.self::quote($name));
                }
            }

            return true;
        } finally {
            $db->statement('set foreign_key_checks = 1');
        }
    }

    private static function key(Connection $db, string $fingerprint): string
    {
        return $db->getDatabaseName().'|'.$fingerprint;
    }

    private static function quote(string $name): string
    {
        return '`'.str_replace('`', '``', $name).'`';
    }

    /** @return array<string, array{type: string, counter: ?int}> */
    private static function tables(Connection $db): array
    {
        $tables = [];

        foreach ($db->select('select table_name as name, table_type as type, auto_increment as counter from information_schema.tables where table_schema = database() order by table_name') as $row) {
            $tables[(string) $row->name] = ['type' => (string) $row->type, 'counter' => $row->counter === null ? null : (int) $row->counter];
        }

        return $tables;
    }

    /**
     * @param  list<string>  $names
     * @return array<string, string>
     */
    private static function creates(Connection $db, array $names): array
    {
        $creates = [];

        foreach ($names as $name) {
            $row = (array) $db->selectOne('show create table '.self::quote($name));
            $creates[$name] = (string) preg_replace('/ AUTO_INCREMENT=\d+/', '', (string) ($row['Create Table'] ?? ''));
        }

        return $creates;
    }

    private static function triggers(Connection $db): string
    {
        return json_encode($db->select('select trigger_name, event_object_table, action_timing, event_manipulation, action_statement from information_schema.triggers where trigger_schema = database() order by trigger_name'), JSON_THROW_ON_ERROR);
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    private static function nonEmpty(Connection $db, array $names): array
    {
        if ($names === []) {
            return [];
        }

        $probes = array_map(static fn (string $name): string => '(select '.$db->getPdo()->quote($name).' as name from '.self::quote($name).' limit 1)', $names);

        return array_map(static fn (object $row): string => (string) $row->name, $db->select(implode(' union all ', $probes)));
    }

    private static function checksum(Connection $db, string $name): ?int
    {
        $row = (array) $db->selectOne('checksum table '.self::quote($name));
        $value = $row['Checksum'] ?? null;

        return $value === null ? null : (int) $value;
    }
}
