<?php

declare(strict_types=1);

use Chatom\Tests\Support\Schema\SchemaDoctorHarness as Harness;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    $this->directory = Harness::boot($this->app);
    Harness::migrate($this->directory);
});

afterEach(fn () => Harness::shutdown($this->directory));

it('reports missing-index when an index is dropped by hand', function (): void {
    $name = collect(Schema::getIndexes('sales_rich'))->first(static fn (array $index): bool => $index['columns'] === ['kind'])['name'];
    Schema::table('sales_rich', static fn (Blueprint $table) => $table->dropIndex($name));

    expect(Harness::kinds())->toContain('missing-index');
});

it('reports unexpected-column for a column no step created', function (): void {
    Schema::table('sales_fixture', static fn (Blueprint $table) => $table->string('stray')->nullable());

    expect(Harness::kinds())->toBe(['unexpected-column']);
});

it('reports unexpected-table for a table named like the space that no step owns', function (): void {
    Schema::create('sales_stray', static fn (Blueprint $table) => $table->string('id'));

    expect(Harness::kinds())->toBe(['unexpected-table']);

    Schema::drop('sales_stray');
});

it('reports missing-table for a dropped table', function (): void {
    Schema::drop('sales_rich');

    expect(Harness::kinds())->toBe(['missing-table']);
});

it('reports column-nullable when a column changes nullability', function (): void {
    Schema::table('sales_fixture', static fn (Blueprint $table) => $table->string('label')->nullable()->change());

    expect(Harness::kinds())->toBe(['column-nullable']);
});

it('reports column-type when a column type changes', function (): void {
    if (! Harness::provable()) {
        $this->markTestSkipped('column types are attested on PostgreSQL and MySQL only');
    }

    Schema::table('sales_rich', static fn (Blueprint $table) => $table->string('code', 64)->change());

    expect(Harness::kinds())->toContain('column-type');
});

it('reports space-drift when the recorded definition no longer matches', function (): void {
    DB::table('sales_space_state')->where('space', 'sales')->update(['fingerprint' => str_repeat('0', 64)]);

    expect(Harness::kinds())->toBe(['space-drift']);
});

it('reports missing-object when a CHECK constraint is dropped by hand', function (): void {
    if (! in_array(Harness::driver(), ['pgsql', 'mysql'], true)) {
        $this->markTestSkipped('CHECK constraints exist on PostgreSQL and MySQL only');
    }

    $check = DB::connection('testing')->getDriverName() === 'pgsql'
        ? DB::selectOne("select conname as name from pg_constraint where contype = 'c' and conrelid = 'sales_rich'::regclass")->name
        : DB::selectOne("select constraint_name as name from information_schema.table_constraints where table_schema = database() and table_name = 'sales_rich' and constraint_type = 'CHECK'")->name;
    DB::statement(Harness::driver() === 'pgsql' ? "alter table sales_rich drop constraint \"{$check}\"" : "alter table sales_rich drop check `{$check}`");

    expect(Harness::kinds())->toContain('missing-object');
});
