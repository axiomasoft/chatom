<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Performance;

use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Generator;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Assert;
use RuntimeException;

/**
 * Plan assertions over SQL captured from a real owner call. PostgreSQL asks whether the named index *can* serve the
 * query (sequential scans discouraged, statistics fresh); MySQL asks whether the optimizer picks it unprompted. A failure
 * prints the complete plan, so the finding can be copied into the plan notes as it is.
 */
final class PlanAssert
{
    private const array PG_INDEX_NODES = ['Index Scan', 'Index Only Scan', 'Bitmap Index Scan'];

    /**
     * Usability, not natural choice: discourage scans, then transactionally remove competing indexes if necessary.
     * DDL is restricted to an isolated *_test database and always restored by rollback, including assertion failures.
     *
     * @param  list<mixed>  $bindings
     * @param  list<string>  $tables
     */
    public static function pgUsable(string $sql, array $bindings, array $tables, string $index, string $kind, ?string $leadingColumn = null): void
    {
        DB::beginTransaction();

        try {
            foreach ($tables as $table) {
                DB::statement('ANALYZE "'.$table.'"');
            }

            DB::statement('SET LOCAL enable_seqscan = off');

            if ($kind === 'order') {
                DB::statement('SET LOCAL enable_sort = off');
            }
            $json = (string) DB::selectOne('EXPLAIN (FORMAT JSON) '.$sql, $bindings)->{'QUERY PLAN'};

            if (! self::pgServes($json, $index, $kind, $leadingColumn)) {
                TestDatabaseGuard::assertSafeForDestructiveWork(DB::connection()->getConfig());
                $actual = (string) DB::selectOne('select current_database() as name')->name;

                if (! str_ends_with($actual, '_test') || $actual !== DB::connection()->getDatabaseName()) {
                    throw new RuntimeException('Index usability DDL requires the actual isolated *_test database.');
                }
                $siblings = DB::select('select ns.nspname as schema_name, t.relname as table_name, c.relname as index_name, con.conname as constraint_name
                    from pg_index i join pg_class c on c.oid = i.indexrelid join pg_class t on t.oid = i.indrelid
                    join pg_namespace ns on ns.oid = t.relnamespace
                    left join pg_constraint con on con.conindid = i.indexrelid and con.conrelid = i.indrelid
                    where i.indrelid = (select indrelid from pg_index join pg_class on pg_class.oid = indexrelid
                        where pg_class.oid = to_regclass(?)) and c.oid <> to_regclass(?)', [$index, $index]);
                $quote = static fn (string $name): string => '"'.str_replace('"', '""', $name).'"';
                foreach ($siblings as $sibling) {
                    if ($sibling->constraint_name !== null) {
                        DB::statement('ALTER TABLE '.$quote($sibling->schema_name).'.'.$quote($sibling->table_name)
                            .' DROP CONSTRAINT '.$quote($sibling->constraint_name).' CASCADE');
                    } else {
                        DB::statement('DROP INDEX '.$quote($sibling->schema_name).'.'.$quote($sibling->index_name));
                    }
                }
                $json = (string) DB::selectOne('EXPLAIN (FORMAT JSON) '.$sql, $bindings)->{'QUERY PLAN'};
            }
        } finally {
            DB::rollBack();
        }

        Assert::assertTrue(self::pgServes($json, $index, $kind, $leadingColumn), "Expected {$kind} access via {$index}.\nSQL: {$sql}\nPlan: {$json}");
    }

    /** The leading column may be cast by the planner, e.g. `(status)::text = ANY (...)` for a varchar column. */
    public static function pgServes(string $json, string $index, string $kind, ?string $leadingColumn = null): bool
    {
        /** @var array<string, mixed> $plan */
        $plan = json_decode($json, true, 512, JSON_THROW_ON_ERROR)[0]['Plan'];

        $nodes = iterator_to_array(self::nodes($plan), false);

        // An order row claims the index delivers the order: a Sort anywhere in the plan means it does not.
        if ($kind === 'order' && array_filter($nodes, static fn (array $node): bool => ($node['Node Type'] ?? '') === 'Sort') !== []) {
            return false;
        }

        return array_any($nodes, fn (array $node): bool => in_array($node['Node Type'] ?? '', self::PG_INDEX_NODES, true)
            && ($node['Index Name'] ?? '') === $index
            && ($kind === 'order' || ($leadingColumn !== null && preg_match('/(?<![a-zA-Z0-9_\'\"])\"?'.preg_quote($leadingColumn, '/').'\"?(?![a-zA-Z0-9_])\)?(?:::[a-z_ ]+?)?\s*(?:=|<>|<=|>=|<|>|\bIS\b)/i', (string) ($node['Index Cond'] ?? '')) === 1)));
    }

    /**
     * Natural choice explains the original owner SQL exactly once, without hints or forcing.
     *
     * @param  list<mixed>  $bindings
     * @param  'filter'|'order'  $kind
     */
    public static function mysqlChoice(string $sql, array $bindings, string $table, string $index, string $kind): void
    {
        DB::select('ANALYZE TABLE `'.$table.'`');
        DB::statement('SET SESSION explain_json_format_version = 1');
        $json = (string) DB::selectOne('EXPLAIN FORMAT=JSON '.$sql, $bindings)->EXPLAIN;

        $names = [$table];
        preg_match_all('/\b(?:from|join)\s+`?'.preg_quote($table, '/').'`?\s+as\s+`?([A-Za-z0-9_]+)`?/i', $sql, $aliases);
        array_push($names, ...$aliases[1]);
        Assert::assertTrue(array_any($names, static fn (string $name): bool => self::mysqlServes($json, $name, $index)), "Expected {$index} to be the natural choice for {$kind} access.\nSQL: {$sql}\nPlan: {$json}");
    }

    public static function mysqlServes(string $json, string $table, string $index): bool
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
