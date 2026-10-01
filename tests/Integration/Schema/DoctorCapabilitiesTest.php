<?php

declare(strict_types=1);

use Chatom\Tests\Support\Schema\CompilesTestSpaces;
use Chatom\Tests\Support\Schema\SchemaDoctorHarness as Harness;
use Illuminate\Support\Facades\DB;

const CAPABILITY_PROOF_MIGRATION = '2026_10_01_000601_chatom_sales_proof_create_proof';

beforeEach(function (): void {
    $this->directory = Harness::boot($this->app, CompilesTestSpaces::proofComponents());
    Harness::migrate($this->directory);
});

afterEach(fn () => Harness::shutdown($this->directory));

/** Runs the statement for the current driver, then expects a finding of the kind on the table and a refused repair. */
function expectDrift(string $postgres, string $mysql, string $kind, string $table, string $subject): void
{
    DB::statement(Harness::driver() === 'pgsql' ? $postgres : $mysql);

    expect(implode("\n", Harness::findingsFor($table)))->toContain("{$kind} {$table}.{$subject}");

    DB::table('migrations')->where('migration', CAPABILITY_PROOF_MIGRATION)->delete();
    [$code, $output] = Harness::command('chatom:schema:repair', ['--space' => 'sales', '--component' => 'proof', '--step' => '2026_10_01_000601_create_proof']);

    expect($code)->toBe(1)->and($output)->toContain('does not match the database')
        ->and(DB::table('migrations')->where('migration', CAPABILITY_PROOF_MIGRATION)->exists())->toBeFalse();
}

beforeEach(function (): void {
    if (! Harness::provable()) {
        $this->markTestSkipped('the catalog proof covers PostgreSQL 17 and MySQL 8.4 only');
    }
});

it('starts from a schema with no finding for the provable tables', function (): void {
    expect(Harness::findingsFor('sales_proof'))->toBe([]);
});

it('detects a varchar length that changed', function (): void {
    expectDrift('alter table sales_proof alter column label type varchar(64)', 'alter table sales_proof modify label varchar(64) not null', 'column-type', 'sales_proof', 'label');
});

it('detects a decimal scale that changed', function (): void {
    expectDrift('alter table sales_proof alter column price type numeric(8,3)', 'alter table sales_proof modify price decimal(8,3) not null', 'column-type', 'sales_proof', 'price');
});

it('detects a timestamp precision that changed', function (): void {
    expectDrift('alter table sales_proof alter column seen_at type timestamp(6)', 'alter table sales_proof modify seen_at datetime(6) null', 'column-type', 'sales_proof', 'seen_at');
});

it('detects a CHECK that kept its name but changed its expression', function (): void {
    $name = Harness::constraintName('sales_proof', 'c');
    Harness::redefineConstraint('sales_proof', 'c', 'check (amount >= 1)');

    expect(implode("\n", Harness::findingsFor('sales_proof')))->toContain("object-definition sales_proof.{$name}");
});

it('detects a foreign key that kept its name but changed ON DELETE', function (): void {
    Harness::redefineConstraint('sales_proof_child', 'f', 'foreign key (fixture_id) references sales_fixture (id) on delete restrict');

    expect(implode("\n", Harness::findingsFor('sales_proof_child')))->toContain('foreign-key-shape sales_proof_child.');
});

it('detects a foreign key that kept its name but changed ON UPDATE', function (): void {
    Harness::redefineConstraint('sales_proof_child', 'f', 'foreign key (fixture_id) references sales_fixture (id) on delete cascade on update cascade');

    expect(implode("\n", Harness::findingsFor('sales_proof_child')))->toContain('foreign-key-shape sales_proof_child.');
});

it('never treats a PostgreSQL deferrable foreign key as proven', function (): void {
    if (Harness::driver() !== 'pgsql') {
        $this->markTestSkipped('deferrability exists on PostgreSQL only');
    }

    $name = Harness::constraintName('sales_proof_child', 'f');
    DB::statement("alter table sales_proof_child alter constraint \"{$name}\" deferrable initially deferred");

    expect(implode("\n", Harness::findingsFor('sales_proof_child')))->toContain("foreign-key-definition-unverified sales_proof_child.{$name}");
});
