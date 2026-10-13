<?php

declare(strict_types=1);

use Chatom\Bench\Dataset\Generator;
use Chatom\Bench\Dataset\Tier;
use Chatom\Bench\Results\Environment;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Chatom\Tests\Fixtures\Performance\PerformanceDataset;
use Chatom\Tests\Performance\QueryPlan\PlanCatalog;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;

// Every test here is skipped unless the suite runs on PostgreSQL with BENCH_EXPLAIN_CATALOG=1. Say so up front: a skipped test still pays its set-up, and
// DatabaseMigrations alone rebuilds the whole schema before each test (seconds on a server engine).
$runsOnThisEngine = TestDatabaseGuard::isPostgresProfile() && getenv('BENCH_EXPLAIN_CATALOG') === '1';

if ($runsOnThisEngine) {
    uses(DatabaseMigrations::class);
} else {
    pest()->group('database-free');
}

it('captures the entire owner catalog on ci cardinalities without planner switches', function (): void {
    // Opt in explicitly: this evidence run belongs to nightly, not every ordinary package test invocation.
    $generator = new Generator(Tier::from('ci'), app(SpaceDefinitions::class), app(SpaceTransactions::class), app(StringEncrypter::class));
    $manifest = $generator->run();
    $dataset = new PerformanceDataset;
    $dataset->seed();
    $report = [];
    foreach (PlanCatalog::tables() as $table) {
        DB::statement('ANALYZE "'.$table.'"');
    }
    foreach (PlanCatalog::servedRows() as $row) {
        DB::beginTransaction();

        try {
            $select = PlanCatalog::select($row, $dataset);
            $plan = json_decode((string) DB::selectOne('EXPLAIN (FORMAT JSON) '.$select['sql'], $select['bindings'])->{'QUERY PLAN'}, true, 512, JSON_THROW_ON_ERROR);
            $report[] = ['row' => $row['row'], 'expected_index' => PlanCatalog::physicalIndex($row), 'sql' => $select['sql'], 'bindings' => $select['bindings'], 'plan' => $plan];
        } finally {
            DB::rollBack();
        }
    }
    $directory = getenv('BENCH_EXPLAIN_OUT') ?: dirname(__DIR__, 3).'/var/bench';

    if (! is_dir($directory)) {
        mkdir($directory, 0775, true);
    }
    file_put_contents($directory.'/explain-ci.json', json_encode([
        'dataset' => $manifest->toArray(),
        'supplement' => PerformanceDataset::ID.' owner fixtures, including forum space',
        'enable_seqscan' => DB::scalar('SHOW enable_seqscan'),
        'host' => Environment::host(),
        'queries' => $report,
    ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    expect($report)->toHaveCount(count(PlanCatalog::servedRows()))
        ->and(DB::scalar('SHOW enable_seqscan'))->toBe('on');
})->skip(! TestDatabaseGuard::isPostgresProfile() || getenv('BENCH_EXPLAIN_CATALOG') !== '1', 'Nightly PostgreSQL owner catalog evidence (BENCH_EXPLAIN_CATALOG=1).');
