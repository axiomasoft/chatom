<?php

declare(strict_types=1);

use Chatom\Testkit\Internal\Services\QueryProbe;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;

pest()->group('database-free');

it('inventories nested JSON plan nodes without losing duplicate scan types', function (): void {
    $plan = [[
        'Plan' => [
            'Node Type' => 'Nested Loop',
            'Plans' => [
                ['Node Type' => 'Index Scan', 'Index Name' => 'messages_channel_idx'],
                ['Node Type' => 'Append', 'Plans' => [
                    ['Node Type' => 'Seq Scan', 'Relation Name' => 'messages_current'],
                    ['Node Type' => 'Seq Scan', 'Relation Name' => 'messages_archive'],
                ]],
            ],
        ],
        'Planning Time' => 0.1,
    ]];
    $before = $plan;

    expect(QueryProbe::nodeTypes($plan))->toEqualCanonicalizing([
        'Nested Loop', 'Index Scan', 'Append', 'Seq Scan', 'Seq Scan',
    ])->and($plan)->toBe($before);
});

it('walks supported plan containers and ignores malformed entries and unrelated metadata', function (array $plan, array $expected): void {
    expect(QueryProbe::nodeTypes($plan))->toEqualCanonicalizing($expected);
})->with([
    'bare node' => [['Node Type' => 'Bitmap Heap Scan'], ['Bitmap Heap Scan']],
    'multiple roots' => [[
        ['Plan' => ['Node Type' => 'Index Only Scan']],
        null,
        'Seq Scan',
        42,
        false,
        ['Plan' => ['Node Type' => 'Seq Scan']],
    ], ['Index Only Scan', 'Seq Scan']],
    'malformed first root' => [[null, ['Plan' => ['Node Type' => 'Sort']]], ['Sort']],
    'mixed nested lists' => [[
        'InitPlan' => [null, ['Node Type' => 'Index Scan']],
        'SubPlan' => ['Node Type' => 'Result'],
    ], ['Index Scan', 'Result']],
    'both child containers' => [[
        'Node Type' => 'Result',
        'Plan' => ['Node Type' => 'Limit'],
        'Plans' => [null, ['Node Type' => 'Index Scan'], ['Node Type' => 'Index Scan'], 'Seq Scan'],
        'Metadata' => ['Node Type' => 'not a plan node'],
    ], ['Result', 'Limit', 'Index Scan', 'Index Scan']],
    'wrapper without node type' => [['Plans' => [['Plan' => ['Node Type' => 'Sort']]]], ['Sort']],
    'invalid node type with valid descendants' => [['Node Type' => 42, 'Plan' => ['Node Type' => 'Aggregate']], ['Aggregate']],
    'invalid containers' => [['Plan' => 'Seq Scan', 'Plans' => false, 'Node Type' => []], []],
    'children without node types' => [['Plans' => [[], ['Actual Rows' => 3], ['Node Type' => null], ['Node Type' => false]]], []],
    'empty input' => [[], []],
]);

/** A DB facade boundary fixture: it records requests and supplies rows without executing SQL. */
function withQueryProbeDatabase(string $driver, array $rows, Closure $assert): void
{
    $database = new class($driver, $rows)
    {
        public array $queries = [];

        public function __construct(private string $driver, private array $rows) {}

        public function getDriverName(): string
        {
            return $this->driver;
        }

        public function select(string $sql, array $bindings): array
        {
            $this->queries[] = ['sql' => $sql, 'bindings' => $bindings];

            return $this->rows;
        }
    };
    withQueryProbeFacade($database, $assert);
}

function withQueryProbeFacade(object $database, Closure $assert): void
{
    $application = Facade::getFacadeApplication();
    $root = $application === null || $application->bound('db') ? DB::getFacadeRoot() : null;

    try {
        Facade::setFacadeApplication(new Container);
        DB::swap($database);
        $assert($database);
    } finally {
        DB::clearResolvedInstance('db');
        Facade::setFacadeApplication($application);

        if ($root !== null) {
            DB::swap($root);
        }
    }
}

function withQueryProbeConnection(Closure $assert): void
{
    $connection = new class(static fn (): never => throw new LogicException('No SQL expected.')) extends Connection
    {
        public function connection(): self
        {
            return $this;
        }
    };
    withQueryProbeFacade($connection, $assert);
}

it('preserves the caller query log and each nested capture window', function (): void {
    withQueryProbeConnection(function (Connection $connection): void {
        $connection->enableQueryLog();
        $connection->logQuery('select 0', []);
        $outer = QueryProbe::capture(function () use ($connection): void {
            $connection->logQuery('select 1', []);
            $inner = QueryProbe::capture(fn () => $connection->logQuery('select ?', [2], 0.5));
            expect($inner->queries)->toBe([['sql' => 'select ?', 'bindings' => [2], 'time_ms' => 0.5]]);
            $connection->logQuery('select 3', []);
        });

        expect($outer->sqlBlob())->toBe("select 1\nselect ?\nselect 3")
            ->and($connection->logging())->toBeTrue()
            ->and(array_column($connection->getQueryLog(), 'query'))->toBe(['select 0', 'select 1', 'select ?', 'select 3']);
    });
});

it('clears a disabled log after repeated, nested and failed captures', function (bool $hasEvents): void {
    withQueryProbeConnection(function (Connection $connection) use ($hasEvents): void {
        $connection->enableQueryLog();
        $connection->logQuery('select 0', [], 1.0);
        $connection->disableQueryLog();
        $events = $hasEvents ? new Dispatcher : null;
        $observed = [];
        if ($events !== null) {
            $connection->setEventDispatcher($events);
            $connection->listen(static function (QueryExecuted $event) use (&$observed): void {
                $observed[] = $event->sql;
            });
        }

        for ($i = 0; $i < 2; $i++) {
            $trace = QueryProbe::capture(function () use ($connection): void {
                $inner = QueryProbe::capture(fn () => $connection->logQuery('select ?', [1], 0.5));
                expect($inner->queries)->toBe([['sql' => 'select ?', 'bindings' => [1], 'time_ms' => 0.5]]);
            });
            expect($trace->queries)->toBe([['sql' => 'select ?', 'bindings' => [1], 'time_ms' => 0.5]])
                ->and($connection->logging())->toBeFalse()
                ->and($connection->getQueryLog())->toBe([]);
        }

        expect(fn () => QueryProbe::capture(function () use ($connection): void {
            $connection->logQuery('select 2', [], 1.0);
            throw new RuntimeException('aborted');
        }))->toThrow(RuntimeException::class, 'aborted');

        expect($connection->logging())->toBeFalse()
            ->and($connection->getQueryLog())->toBe([])
            ->and($connection->getEventDispatcher())->toBe($events)
            ->and($connection->totalQueryDuration())->toBe(3.0)
            ->and($observed)->toBe($hasEvents ? ['select ?', 'select ?', 'select 2'] : []);
    });
})->with([true, false]);

it('restores query logging after a failing capture', function (bool $logging): void {
    withQueryProbeConnection(function (Connection $connection) use ($logging): void {
        if ($logging) {
            $connection->enableQueryLog();
        }

        expect(fn () => QueryProbe::capture(function () use ($connection): void {
            $connection->logQuery('select 1', []);
            throw new RuntimeException('aborted');
        }))->toThrow(RuntimeException::class, 'aborted');

        expect($connection->logging())->toBe($logging)
            ->and(array_column($connection->getQueryLog(), 'query'))->toBe($logging ? ['select 1'] : []);
    });
})->with([true, false]);

it('does not issue an EXPLAIN request for non PostgreSQL drivers', function (string $driver): void {
    withQueryProbeDatabase($driver, [], function (object $database): void {
        expect(QueryProbe::explainSelect('select * from messages where channel_id = ?', ['c-1']))->toBeNull()
            ->and($database->queries)->toBe([]);
    });
})->with(['sqlite', 'mysql']);

it('decodes EXPLAIN JSON rows and forwards the SELECT bindings without interpolation', function (): void {
    $plan = [['Plan' => ['Node Type' => 'Index Scan', 'Index Name' => 'messages_channel_idx']]];

    withQueryProbeDatabase('pgsql', [(object) ['QUERY PLAN' => json_encode($plan, JSON_THROW_ON_ERROR)]], function (object $database) use ($plan): void {
        expect(QueryProbe::explainSelect('select * from messages where channel_id = ? and status = ?', ['c-1', 'pending']))->toBe($plan)
            ->and($database->queries)->toBe([[
                'sql' => 'explain (analyze false, buffers, format json) select * from messages where channel_id = ? and status = ?',
                'bindings' => ['c-1', 'pending'],
            ]]);
    });
});

it('refuses EXPLAIN responses without a JSON array or object payload', function (array $rows): void {
    withQueryProbeDatabase('pgsql', $rows, function (object $database): void {
        expect(QueryProbe::explainSelect('select 1', []))->toBeNull()
            ->and($database->queries)->toHaveCount(1);
    });
})->with([
    'no rows' => [[]],
    'non object row' => [[['QUERY PLAN' => '[]']]],
    'missing payload' => [[(object) []]],
    'non string payload' => [[(object) ['QUERY PLAN' => []]]],
    'malformed JSON' => [[(object) ['QUERY PLAN' => '{broken']]],
    'JSON scalar' => [[(object) ['QUERY PLAN' => '42']]],
    'JSON null' => [[(object) ['QUERY PLAN' => 'null']]],
]);
