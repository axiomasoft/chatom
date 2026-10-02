<?php

declare(strict_types=1);

use Chatom\Tests\Support\Schema\SchemaDoctorHarness as Harness;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const RICH_MIGRATION = '2026_10_01_000401_chatom_sales_rich_create_rich';

const RICH_OPTIONS = ['--space' => 'sales', '--component' => 'rich', '--step' => '2026_10_01_000401_create_rich'];

beforeEach(function (): void {
    $this->directory = Harness::boot($this->app);
    Harness::migrate($this->directory);
});

afterEach(fn () => Harness::shutdown($this->directory));

function journalHas(string $migration): bool
{
    return DB::table('migrations')->where('migration', $migration)->exists();
}

it('refuses to record a step that is already in the journal', function (): void {
    [$code, $output] = Harness::command('chatom:schema:repair', RICH_OPTIONS);

    expect($code)->toBe(1)->and($output)->toContain('already in the migrations journal');
});

it('refuses an unknown step', function (): void {
    [$code, $output] = Harness::command('chatom:schema:repair', [...RICH_OPTIONS, '--step' => 'nope']);

    expect($code)->toBe(1)->and($output)->toContain('has no step');
});

it('repairs a matching step including primary, UNIQUE and IN-CHECK on supported catalogs', function (): void {
    DB::table('migrations')->where('migration', RICH_MIGRATION)->delete();

    [$code, $output] = Harness::command('chatom:schema:repair', RICH_OPTIONS);

    if (Harness::provable()) {
        expect($code)->toBe(0)->and(journalHas(RICH_MIGRATION))->toBeTrue();
    } else {
        expect($code)->toBe(1)->and($output)->toContain('unverified')->and(journalHas(RICH_MIGRATION))->toBeFalse();
    }
});

it('refuses with the differences and leaves the journal untouched when an object differs', function (): void {
    DB::table('migrations')->where('migration', RICH_MIGRATION)->delete();
    $name = collect(Schema::getIndexes('sales_rich'))->first(static fn (array $index): bool => $index['columns'] === ['kind'])['name'];
    Schema::table('sales_rich', static fn (Blueprint $table) => $table->dropIndex($name));

    [$code, $output] = Harness::command('chatom:schema:repair', RICH_OPTIONS);

    expect($code)->toBe(1)->and($output)->toContain('missing-index sales_rich.')->and(journalHas(RICH_MIGRATION))->toBeFalse();
});

it('never creates or alters an object while refusing', function (): void {
    DB::table('migrations')->where('migration', RICH_MIGRATION)->delete();
    Schema::table('sales_rich', static fn (Blueprint $table) => $table->string('stray')->nullable());
    $before = Schema::getColumnListing('sales_rich');

    Harness::command('chatom:schema:repair', RICH_OPTIONS);

    expect(Schema::getColumnListing('sales_rich'))->toBe($before);
});
