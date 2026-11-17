<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Services;

use Illuminate\Support\Facades\DB;
use Packman\Attributes\Internal;

/**
 * Captures SQL for a QRY-* owner and, on PostgreSQL, records EXPLAIN JSON.
 * SQLite traces are query-count evidence only — never a plan or contention proof.
 */
#[Internal]
final class QueryProbe
{
    /**
     * @param  callable(): mixed  $action
     */
    public static function capture(callable $action): QueryTrace
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $action();
            $log = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $queries = [];

        foreach ($log as $row) {
            $queries[] = [
                'sql' => $row['query'],
                'bindings' => array_values($row['bindings']),
                'time_ms' => (float) ($row['time'] ?? 0),
            ];
        }

        return new QueryTrace($queries);
    }

    /**
     * @param  list<mixed>  $bindings
     * @return array<string, mixed>|null
     */
    public static function explainSelect(string $sql, array $bindings): ?array
    {
        if (DB::getDriverName() !== 'pgsql') {
            return null;
        }

        $rows = DB::select('explain (analyze false, buffers, format json) '.$sql, $bindings);
        $first = $rows[0] ?? null;

        if (! is_object($first)) {
            return null;
        }

        $payload = $first->{'QUERY PLAN'} ?? null;

        if (! is_string($payload)) {
            return null;
        }

        /** @var array<string, mixed>|null $decoded */
        $decoded = json_decode($payload, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Walk a PostgreSQL JSON plan for Index Scan / Seq Scan node types.
     *
     * @param  array<string, mixed>  $plan
     * @return list<string>
     */
    public static function nodeTypes(array $plan): array
    {
        $types = [];
        $stack = [$plan];

        while ($stack !== []) {
            $node = array_pop($stack);

            if (! is_array($node)) {
                continue;
            }

            if (isset($node[0]) && is_array($node[0])) {
                foreach ($node as $child) {
                    $stack[] = $child;
                }

                continue;
            }

            if (isset($node['Plan']) && is_array($node['Plan'])) {
                $stack[] = $node['Plan'];
            }

            if (isset($node['Plans']) && is_array($node['Plans'])) {
                foreach ($node['Plans'] as $child) {
                    $stack[] = $child;
                }
            }

            foreach (['InitPlan', 'SubPlan'] as $nested) {
                if (! isset($node[$nested]) || ! is_array($node[$nested])) {
                    continue;
                }
                $children = $node[$nested];

                if (isset($children[0]) && is_array($children[0])) {
                    foreach ($children as $child) {
                        $stack[] = $child;
                    }

                    continue;
                }
                $stack[] = $children;
            }

            if (isset($node['Node Type']) && is_string($node['Node Type'])) {
                $types[] = $node['Node Type'];
            }
        }

        return $types;
    }
}
