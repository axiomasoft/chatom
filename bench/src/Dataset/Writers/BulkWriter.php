<?php

declare(strict_types=1);

namespace Chatom\Bench\Dataset\Writers;

use Chatom\Bench\Results\Values;
use Illuminate\Database\Connection;
use Pdo\Pgsql;
use RuntimeException;

/** The only way the generator writes rows: COPY on PostgreSQL, chunked multi-row inserts elsewhere. */
final class BulkWriter
{
    private const int COPY_BATCH = 10000;

    private const int INSERT_BATCH = 500;

    /**
     * @param  list<string>  $columns
     * @param  iterable<array<string, scalar|null>>  $rows
     */
    public function write(Connection $db, string $table, array $columns, iterable $rows): int
    {
        return $db->getDriverName() === 'pgsql'
            ? $this->copy($db, $table, $columns, $rows)
            : $this->insert($db, $table, $columns, $rows);
    }

    /**
     * @param  list<string>  $columns
     * @param  iterable<array<string, scalar|null>>  $rows
     */
    private function copy(Connection $db, string $table, array $columns, iterable $rows): int
    {
        $db->reconnectIfMissingConnection();
        $pdo = $db->getPdo();

        if (! $pdo instanceof Pgsql) {
            throw new RuntimeException('PostgreSQL COPY requires a PDO connection created with PDO::connect().');
        }

        $fields = implode(',', $columns);
        // The NULL marker goes through an E'' literal (two backslashes become the single-backslash `\N` of copyField).
        $flush = static function (array $buffer) use ($pdo, $table, $fields): void {
            $done = $pdo->copyFromArray($table, $buffer, "\t", '\\\\N', $fields);

            if ($done === false) {
                throw new RuntimeException("COPY into [{$table}] failed.");
            }
        };
        $count = 0;
        $buffer = [];

        foreach ($rows as $row) {
            $buffer[] = implode("\t", array_map(static fn (string $column): string => self::copyField($row[$column] ?? null), $columns));

            if (count($buffer) === self::COPY_BATCH) {
                $flush($buffer);
                $count += self::COPY_BATCH;
                $buffer = [];
            }
        }

        if ($buffer !== []) {
            $flush($buffer);
            $count += count($buffer);
        }

        return $count;
    }

    /**
     * @param  list<string>  $columns
     * @param  iterable<array<string, scalar|null>>  $rows
     */
    private function insert(Connection $db, string $table, array $columns, iterable $rows): int
    {
        $count = 0;
        $chunk = [];

        foreach ($rows as $row) {
            $chunk[] = array_combine($columns, array_map(static fn (string $column): bool|float|int|string|null => $row[$column] ?? null, $columns));

            if (count($chunk) === self::INSERT_BATCH) {
                $db->table($table)->insert($chunk);
                $count += self::INSERT_BATCH;
                $chunk = [];
            }
        }

        if ($chunk !== []) {
            $db->table($table)->insert($chunk);
            $count += count($chunk);
        }

        return $count;
    }

    private static function copyField(mixed $value): string
    {
        return match (true) {
            $value === null => '\\N',
            is_bool($value) => $value ? 't' : 'f',
            default => strtr(Values::string($value), ['\\' => '\\\\', "\t" => '\\t', "\n" => '\\n', "\r" => '\\r']),
        };
    }
}
