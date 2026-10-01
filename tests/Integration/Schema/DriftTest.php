<?php

declare(strict_types=1);

use Chatom\Tests\Support\Schema\SchemaDoctorHarness as Harness;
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

it('refuses to accept the definition while unverified shapes remain, and leaves the state row alone', function (): void {
    // space_state itself has a primary key whose modifiers are unverified (DA-03), so a full space cannot reach doctor = 0 yet.
    [$code, $output] = Harness::command('chatom:schema:repair', ['--space' => 'sales', '--accept-definition' => true]);

    expect($code)->toBe(1)->and($output)->toContain('does not match its current definition')
        ->and(DB::table('sales_space_state')->where('space', 'sales')->value('table_prefix'))->toBe('old');
});

it('refuses to accept the definition while a structural difference remains', function (): void {
    DB::statement('drop table sales_notes');

    [$code, $output] = Harness::command('chatom:schema:repair', ['--space' => 'sales', '--accept-definition' => true]);

    expect($code)->toBe(1)->and($output)->toContain('missing-table sales_notes')
        ->and(DB::table('sales_space_state')->where('space', 'sales')->value('table_prefix'))->toBe('old');
});
