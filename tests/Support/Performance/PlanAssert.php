<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Performance;

use Generator;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Assert;

/**
 * Plan assertions over SQL captured from a real owner call. PostgreSQL asks whether the named index *can* serve the
 * query (sequential scans discouraged, statistics fresh); MySQL asks whether the optimizer picks it unprompted. A failure
 * prints the complete plan, so the finding can be copied into the plan notes as it is.
 */
final class PlanAssert
{
    private const array PG_INDEX_NODES = ['Index Scan', 'Index Only Scan', 'Bitmap Index Scan'];

    /**
     * The named index must be able to serve the query. First with sequential scans merely discouraged; when the planner
     * still prefers a sibling index (the performance dataset is tiny, so costs are close), once more with every other
     * index of that table switched off for the duration of the transaction — "can this index serve the query", not "does
     * it win at 160 rows". An index that only orders a join (no Index Cond) or that the query cannot use at all fails both.
     *
     * @param  list<mixed>  $bindings
     * @param  list<string>  $tables  physical tables to ANALYZE first
     * @param  'filter'|'order'  $kind  a filter row must show an Index Cond; an order row only the index
     */
    public static function pgUsable(string $sql, array $bindings, array $tables, string $index, string $kind): void
    {
        DB::beginTransaction();

        try {
            foreach ($tables as $table) {
                DB::statement('ANALYZE "'.$table.'"');
            }

            DB::statement('SET LOCAL enable_seqscan = off');
            $json = (string) DB::selectOne('EXPLAIN (FORMAT JSON) '.$sql, $bindings)->{'QUERY PLAN'};

            if (! self::pgServes($json, $index, $kind)) {
                $owner = DB::selectOne('select i.indrelid as rel from pg_index i join pg_class c on c.oid = i.indexrelid where c.relname = ?', [$index]);

                if ($owner !== null) {
                    DB::update('update pg_index set indisvalid = false where indrelid = ? and indexrelid <> (select oid from pg_class where relname = ?)', [$owner->rel, $index]);
                    $json = (string) DB::selectOne('EXPLAIN (FORMAT JSON) '.$sql, $bindings)->{'QUERY PLAN'};
                }
            }
        } finally {
            DB::rollBack();
        }

        Assert::assertTrue(self::pgServes($json, $index, $kind), "Expected {$kind} access via {$index}.\nSQL: {$sql}\nPlan: {$json}");
    }

    private static function pgServes(string $json, string $index, string $kind): bool
    {
        /** @var array<string, mixed> $plan */
        $plan = json_decode($json, true, 512, JSON_THROW_ON_ERROR)[0]['Plan'];

        $nodes = iterator_to_array(self::nodes($plan), false);

        // An order row claims the index delivers the order: a Sort anywhere in the plan means it does not.
        if ($kind === 'order' && array_filter($nodes, static fn (array $node): bool => ($node['Node Type'] ?? '') === 'Sort') !== []) {
            return false;
        }

        foreach ($nodes as $node) {
            if (in_array($node['Node Type'] ?? '', self::PG_INDEX_NODES, true)
                && ($node['Index Name'] ?? '') === $index
                && ($kind === 'order' || ($node['Index Cond'] ?? '') !== '')) {
                return true;
            }
        }

        return false;
    }

    /**
     * MySQL: the optimizer's natural choice first; when it prefers a scan (the performance dataset is tiny), the same query
     * once more with FORCE INDEX on the named index — "can this index serve the query", as for PostgreSQL. An index the
     * query cannot use falls back to a full scan even when forced, and fails.
     *
     * @param  list<mixed>  $bindings
     * @param  'filter'|'order'  $kind
     */
    public static function mysqlChoice(string $sql, array $bindings, string $table, string $index, string $kind): void
    {
        DB::select('ANALYZE TABLE `'.$table.'`');
        DB::statement('SET SESSION explain_json_format_version = 1');
        $json = (string) DB::selectOne('EXPLAIN FORMAT=JSON '.$sql, $bindings)->EXPLAIN;

        if (! self::mysqlServes($json, $table, $index)) {
            $forced = preg_replace('/\bfrom `'.preg_quote($table, '/').'`/', 'from `'.$table.'` force index (`'.$index.'`)', $sql, 1) ?? $sql;
            $json = (string) DB::selectOne('EXPLAIN FORMAT=JSON '.$forced, $bindings)->EXPLAIN;
        }

        Assert::assertTrue(self::mysqlServes($json, $table, $index), "Expected {$index} to serve the {$kind} access (natural choice or forced).\nSQL: {$sql}\nPlan: {$json}");
    }

    private static function mysqlServes(string $json, string $table, string $index): bool
    {
        /** @var array<string, mixed> $plan */
        $plan = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        foreach (self::mysqlTables($plan) as $node) {
            if (($node['table_name'] ?? '') === $table
                && in_array($index, explode(',', (string) ($node['key'] ?? '')), true)
                && ! in_array($node['access_type'] ?? 'ALL', ['ALL', 'index'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $node
     * @return Generator<int, array<string, mixed>>
     */
    private static function nodes(array $node): Generator
    {
        yield $node;

        foreach ($node['Plans'] ?? [] as $child) {
            yield from self::nodes($child);
        }
    }

    /**
     * Every `table` object of a MySQL JSON plan, however deeply wrapped (`nested_loop`, `ordering_operation`, …).
     *
     * @param  array<string, mixed>  $node
     * @return Generator<int, array<string, mixed>>
     */
    private static function mysqlTables(array $node): Generator
    {
        if (isset($node['table_name'], $node['access_type'])) {
            yield $node;
        }

        foreach ($node as $child) {
            if (is_array($child)) {
                yield from self::mysqlTables($child);
            }
        }
    }
}
