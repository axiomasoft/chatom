<?php

declare(strict_types=1);

use Chatom\Tests\Support\Schema\SchemaDoctorHarness as Harness;
use Chatom\Tests\Support\Schema\SchemaDump;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->directory = Harness::boot($this->app);
    Harness::migrate($this->directory);
    DB::table('sales_space_state')->where('space', 'sales')->update(['fingerprint' => str_repeat('0', 64), 'table_prefix' => 'old']);
});

afterEach(fn () => Harness::shutdown($this->directory));

it('reports the drift of the recorded space definition', function (): void {
    expect(Harness::kinds())->toBe(['space-drift']);
});

it('accepts a proven current definition without changing DDL or the migration journal', function (): void {
    $journal = DB::table('migrations')->orderBy('id')->get()->toArray();
    $ddl = SchemaDump::normalize(DB::connection('testing'), 'sales_');
    [$code, $output] = Harness::command('chatom:schema:repair', ['--space' => 'sales', '--accept-definition' => true]);

    if (Harness::provable()) {
        expect($code)->toBe(0)
            ->and(DB::table('sales_space_state')->where('space', 'sales')->value('table_prefix'))->toBe('sales')
            ->and(Harness::doctor())->toBe([0, []]);
    } else {
        expect($code)->toBe(1)->and($output)->toContain('unverified')
            ->and(DB::table('sales_space_state')->where('space', 'sales')->value('table_prefix'))->toBe('old');
    }
    expect(DB::table('migrations')->orderBy('id')->get()->toArray())->toEqual($journal)
        ->and(SchemaDump::normalize(DB::connection('testing'), 'sales_'))->toBe($ddl);
});

it('refuses to accept the definition while a structural difference remains', function (): void {
    DB::statement('drop table sales_notes');

    [$code, $output] = Harness::command('chatom:schema:repair', ['--space' => 'sales', '--accept-definition' => true]);

    expect($code)->toBe(1)->and($output)->toContain('missing-table sales_notes')
        ->and(DB::table('sales_space_state')->where('space', 'sales')->value('table_prefix'))->toBe('old');
});
