<?php

declare(strict_types=1);

use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Chatom\Tests\Fixtures\Performance\PerformanceDataset;
use Chatom\Tests\Performance\QueryPlan\PlanCatalog;
use Chatom\Tests\Support\Performance\PlanAssert;
use Illuminate\Foundation\Testing\DatabaseMigrations;

// A real transaction (not a RefreshDatabase savepoint) lets PlanAssert scope ANALYZE and SET LOCAL.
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

it('serves every cataloged owner query through its documented index on PostgreSQL', function (array $row): void {
    $select = PlanCatalog::select($row, $this->dataset);

    PlanAssert::pgUsable($select['sql'], $select['bindings'], PlanCatalog::tables(), PlanCatalog::physicalIndex($row), (string) $row['kind'], $row['leading_column'] ?? null);
})->with(fn (): array => PlanCatalog::named(PlanCatalog::servedRows()))
    ->skip(! TestDatabaseGuard::isPostgresProfile(), TestDatabaseGuard::PGSQL_ONLY_REASON);
