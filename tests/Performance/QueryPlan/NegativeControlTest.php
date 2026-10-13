<?php

declare(strict_types=1);

use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Chatom\Tests\Fixtures\Performance\PerformanceDataset;
use Chatom\Tests\Performance\QueryPlan\PlanCatalog;
use Chatom\Tests\Support\Performance\PlanAssert;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\ExpectationFailedException;

// Every test here is skipped unless the suite runs on PostgreSQL. Say so up front: a skipped test still pays its set-up, and
// DatabaseMigrations alone rebuilds the whole schema before each test (seconds on a server engine).
$runsOnThisEngine = TestDatabaseGuard::isPostgresProfile();

if ($runsOnThisEngine) {
    uses(DatabaseMigrations::class);
} else {
    pest()->group('database-free');
}

beforeEach(function () use ($runsOnThisEngine): void {
    if (! $runsOnThisEngine) {
        return;
    }

    $this->dataset = new PerformanceDataset;
    $this->dataset->seed();
});

it('fails the plan assertion once the index that serves history is dropped', function (): void {
    $row = collect(PlanCatalog::rows())->firstWhere('index', 'channel_position_unique');
    $select = PlanCatalog::select($row, $this->dataset);
    $index = PlanCatalog::physicalIndex($row);
    $table = PlanCatalog::physicalTable('messages');

    // The assertion holds while the index exists …
    PlanAssert::pgUsable($select['sql'], $select['bindings'], PlanCatalog::tables(), $index, 'order');

    // … and is the thing that breaks when the index is gone (the unique constraint owns the index).
    DB::beginTransaction();

    try {
        $sql = (string) file_get_contents(dirname(__DIR__, 3).'/bench/negative-controls/drop-history-index.sql');
        $sql = strtr($sql, ['chatom_messages_channel_position_unique' => '"'.$index.'"', 'chatom_messages' => '"'.$table.'"']);
        DB::statement($sql);

        expect(fn () => PlanAssert::pgUsable($select['sql'], $select['bindings'], PlanCatalog::tables(), $index, 'order'))
            ->toThrow(ExpectationFailedException::class, 'Expected order access via '.$index);
    } finally {
        DB::rollBack();
    }
})->skip(! TestDatabaseGuard::isPostgresProfile(), TestDatabaseGuard::PGSQL_ONLY_REASON);

it('restores competing indexes after a failing usability assertion', function (): void {
    $row = collect(PlanCatalog::rows())->firstWhere('index', 'channel_sender_client_unique');
    $select = PlanCatalog::select($row, $this->dataset);
    $indexes = static fn (): array => DB::select('select indexname, indexdef from pg_indexes where schemaname = current_schema() order by tablename, indexname');
    $before = $indexes();
    expect(fn () => PlanAssert::pgUsable($select['sql'], $select['bindings'], PlanCatalog::tables(), PlanCatalog::physicalIndex($row), 'filter', 'unrelated_column'))
        ->toThrow(ExpectationFailedException::class, 'Expected filter access');
    expect($indexes())->toEqual($before);
})->skip(! TestDatabaseGuard::isPostgresProfile(), TestDatabaseGuard::PGSQL_ONLY_REASON);
