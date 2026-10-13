<?php

declare(strict_types=1);

use Chatom\Tests\Fixtures\Performance\PerformanceDataset;
use Chatom\Tests\Performance\QueryPlan\PlanCatalog;
use Chatom\Tests\Support\Performance\PlanAssert;
use Illuminate\Foundation\Testing\DatabaseMigrations;

// Every test here is skipped unless the suite runs on MySQL. Say so up front: a skipped test still pays its set-up, and
// DatabaseMigrations alone rebuilds the whole schema before each test (seconds on a server engine).
$runsOnThisEngine = PlanCatalog::driver() === 'mysql';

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

const MYSQL_ONLY_REASON = 'MySQL-only proof (optimizer natural choice, EXPLAIN FORMAT=JSON); not applicable on this driver.';

it('lets the MySQL optimizer choose the documented index for every cataloged owner query', function (array $row): void {
    $select = PlanCatalog::select($row, $this->dataset);

    PlanAssert::mysqlChoice($select['sql'], $select['bindings'], PlanCatalog::physicalTable((string) $row['table']), PlanCatalog::physicalIndex($row), (string) $row['kind']);
})->with(fn (): array => PlanCatalog::named(PlanCatalog::mysqlRows()))
    ->skip(PlanCatalog::driver() !== 'mysql', MYSQL_ONLY_REASON);
