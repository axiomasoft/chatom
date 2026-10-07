<?php

declare(strict_types=1);

use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Chatom\Tests\Fixtures\Performance\PerformanceDataset;
use Chatom\Tests\Performance\QueryPlan\PlanCatalog;
use Chatom\Tests\Support\Performance\PlanAssert;
use Illuminate\Foundation\Testing\DatabaseMigrations;

// A real transaction (not a RefreshDatabase savepoint) lets PlanAssert scope ANALYZE and SET LOCAL.
uses(DatabaseMigrations::class);

beforeEach(function (): void {
    $this->dataset = new PerformanceDataset;
    $this->dataset->seed();
});

it('serves every cataloged owner query through its documented index on PostgreSQL', function (array $row): void {
    $select = PlanCatalog::select($row, $this->dataset);

    PlanAssert::pgUsable($select['sql'], $select['bindings'], PlanCatalog::tables(), PlanCatalog::physicalIndex($row), (string) $row['kind'], $row['leading_column'] ?? null);
})->with(fn (): array => PlanCatalog::named(PlanCatalog::servedRows()))
    ->skip(! TestDatabaseGuard::isPostgresProfile(), TestDatabaseGuard::PGSQL_ONLY_REASON);
