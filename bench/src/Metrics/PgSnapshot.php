<?php

declare(strict_types=1);

namespace Chatom\Bench\Metrics;

use Illuminate\Database\Connection;
use Throwable;

/**
 * PostgreSQL counters before and after a measurement window (D26 §4). Only columns common to PostgreSQL 17 and 18 are
 * read; statistics are never reset, so overlapping runs and the server's own history stay intact. Other drivers
 * yield an empty snapshot. A server without `pg_stat_statements` still reports WAL, buffer and rollback counters.
 */
final class PgSnapshot
{
    public const int TOP = 20;

    /**
     * @return array{statements: array<string, array<string, int|float|string>>, wal_bytes: int, database: array<string, int>}
     */
    public static function capture(Connection $db): array
    {
        $snapshot = ['statements' => [], 'wal_bytes' => 0, 'database' => ['blks_hit' => 0, 'blks_read' => 0, 'deadlocks' => 0, 'xact_commit' => 0, 'xact_rollback' => 0]];

        if ($db->getDriverName() !== 'pgsql') {
            return $snapshot;
        }

        if (self::hasStatements($db)) {
            $rows = $db->select(
                'SELECT queryid::text AS queryid, calls, total_exec_time, rows, shared_blks_hit, shared_blks_read, wal_bytes, left(query, 500) AS query '
                .'FROM pg_stat_statements WHERE dbid = (SELECT oid FROM pg_database WHERE datname = current_database())',
            );

            foreach ($rows as $row) {
                $snapshot['statements'][(string) $row->queryid] = [
                    'calls' => (int) $row->calls,
                    'total_exec_time' => (float) $row->total_exec_time,
                    'rows' => (int) $row->rows,
                    'shared_blks_hit' => (int) $row->shared_blks_hit,
                    'shared_blks_read' => (int) $row->shared_blks_read,
                    'wal_bytes' => (int) $row->wal_bytes,
                    'query' => (string) $row->query,
                ];
            }
        }

        $snapshot['wal_bytes'] = (int) $db->scalar('SELECT wal_bytes::bigint FROM pg_stat_wal');
        $stats = $db->selectOne('SELECT blks_hit, blks_read, deadlocks, xact_commit, xact_rollback FROM pg_stat_database WHERE datname = current_database()');

        if ($stats !== null) {
            foreach ($snapshot['database'] as $column => $_) {
                $snapshot['database'][$column] = (int) $stats->{$column};
            }
        }

        return $snapshot;
    }

    /**
     * Counter deltas of one window, statements ranked by total execution time.
     *
     * @param  array{statements: array<string, array<string, int|float|string>>, wal_bytes: int, database: array<string, int>}  $begin
     * @param  array{statements: array<string, array<string, int|float|string>>, wal_bytes: int, database: array<string, int>}  $end
     * @return array{statements: array<string, array<string, int|float|string>>, wal_bytes: int, blks_hit: int, blks_read: int, deadlocks: int, xact_rollback: int}
     */
    public static function delta(array $begin, array $end): array
    {
        $statements = [];

        foreach ($end['statements'] as $queryId => $after) {
            $before = $begin['statements'][$queryId] ?? null;
            $calls = (int) $after['calls'] - (int) ($before['calls'] ?? 0);

            if ($calls <= 0) {
                continue;
            }

            $statements[$queryId] = [
                'calls' => $calls,
                'total_exec_time' => (float) $after['total_exec_time'] - (float) ($before['total_exec_time'] ?? 0),
                'rows' => (int) $after['rows'] - (int) ($before['rows'] ?? 0),
                'shared_blks_hit' => (int) $after['shared_blks_hit'] - (int) ($before['shared_blks_hit'] ?? 0),
                'shared_blks_read' => (int) $after['shared_blks_read'] - (int) ($before['shared_blks_read'] ?? 0),
                'wal_bytes' => (int) $after['wal_bytes'] - (int) ($before['wal_bytes'] ?? 0),
                'query' => (string) $after['query'],
            ];
        }

        return [
            'statements' => $statements,
            'wal_bytes' => max(0, $end['wal_bytes'] - $begin['wal_bytes']),
            'blks_hit' => max(0, $end['database']['blks_hit'] - $begin['database']['blks_hit']),
            'blks_read' => max(0, $end['database']['blks_read'] - $begin['database']['blks_read']),
            'deadlocks' => max(0, $end['database']['deadlocks'] - $begin['database']['deadlocks']),
            'xact_rollback' => max(0, $end['database']['xact_rollback'] - $begin['database']['xact_rollback']),
        ];
    }

    /**
     * Sum several window deltas (stages and repetitions of one profile run).
     *
     * @param  list<array{statements: array<string, array<string, int|float|string>>, wal_bytes: int, blks_hit: int, blks_read: int, deadlocks: int, xact_rollback: int}>  $deltas
     * @return array{statements: array<string, array<string, int|float|string>>, wal_bytes: int, blks_hit: int, blks_read: int, deadlocks: int, xact_rollback: int}
     */
    public static function merge(array $deltas): array
    {
        $merged = ['statements' => [], 'wal_bytes' => 0, 'blks_hit' => 0, 'blks_read' => 0, 'deadlocks' => 0, 'xact_rollback' => 0];

        foreach ($deltas as $delta) {
            foreach (['wal_bytes', 'blks_hit', 'blks_read', 'deadlocks', 'xact_rollback'] as $counter) {
                $merged[$counter] += $delta[$counter];
            }

            foreach ($delta['statements'] as $queryId => $statement) {
                if (! isset($merged['statements'][$queryId])) {
                    $merged['statements'][$queryId] = $statement;

                    continue;
                }

                foreach (['calls', 'total_exec_time', 'rows', 'shared_blks_hit', 'shared_blks_read', 'wal_bytes'] as $counter) {
                    $merged['statements'][$queryId][$counter] += $statement[$counter];
                }
            }
        }

        return $merged;
    }

    /**
     * The `db` block of result format v1.
     *
     * @param  array{statements: array<string, array<string, int|float|string>>, wal_bytes: int, blks_hit: int, blks_read: int, deadlocks: int, xact_rollback: int}  $delta
     * @param  array{samples: int, max_waiting: int, p95_waiting: int}  $lockWait
     * @return array<string, mixed>
     */
    public static function block(array $delta, array $lockWait): array
    {
        $statements = $delta['statements'];
        uasort($statements, static fn (array $a, array $b): int => $b['total_exec_time'] <=> $a['total_exec_time']);
        $top = [];

        foreach (array_slice($statements, 0, self::TOP, true) as $queryId => $statement) {
            $top[] = [
                'queryid' => (string) $queryId,
                'calls' => (int) $statement['calls'],
                'total_ms' => round((float) $statement['total_exec_time'], 3),
                'mean_ms' => round((float) $statement['total_exec_time'] / max(1, (int) $statement['calls']), 4),
                'rows' => (int) $statement['rows'],
                'shared_hit' => (int) $statement['shared_blks_hit'],
                'shared_read' => (int) $statement['shared_blks_read'],
                'wal_bytes' => (int) $statement['wal_bytes'],
                'query' => (string) $statement['query'],
            ];
        }

        $blocks = $delta['blks_hit'] + $delta['blks_read'];

        return [
            'statements_top' => $top,
            'wal_bytes' => $delta['wal_bytes'],
            'blks_hit_ratio' => $blocks === 0 ? 1.0 : round($delta['blks_hit'] / $blocks, 5),
            'deadlocks' => $delta['deadlocks'],
            'xact_rollback' => $delta['xact_rollback'],
            'lock_wait' => $lockWait,
        ];
    }

    private static function hasStatements(Connection $db): bool
    {
        try {
            $present = (bool) $db->scalar("SELECT count(*) FROM pg_extension WHERE extname = 'pg_stat_statements'");

            if (! $present) {
                $db->statement('CREATE EXTENSION IF NOT EXISTS pg_stat_statements');
            }

            $db->select('SELECT 1 FROM pg_stat_statements LIMIT 1');

            return true;
        } catch (Throwable) {
            // Not preloaded (the disposable test server): the other counters still work. A failed statement aborts a
            // surrounding transaction, but the collector connection runs in autocommit.
            return false;
        }
    }
}
