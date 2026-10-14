<?php

declare(strict_types=1);

use Chatom\Schema\Exceptions\SchemaStateException;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Chatom\Tests\Fixtures\Modules\WithoutModules;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class, WithoutModules::class);

/**
 * D13: a module installed earlier and left out of `chatom.modules` keeps its tables and its journal rows. Its steps
 * show up as installed-inactive, nothing drops them, and a step that has not run yet fails with the module hint.
 */
const INACTIVE_STEP = '2026_10_01_000101_chatom_default_attachments_create_attachments';

beforeEach(function (): void {
    // MySQL DDL commits implicitly: the table outlives the test transaction, so drop what an earlier test of this worker left.
    Schema::dropIfExists('chatom_attachments');
    Schema::create('chatom_attachments', static function (Blueprint $table): void {
        $table->string('id')->primary();
    });
    DB::table('migrations')->insert(['migration' => INACTIVE_STEP, 'batch' => 1]);
});

afterEach(function (): void {
    Schema::dropIfExists('chatom_attachments');
});

/** @return array<string, string> migration => state */
function inactiveStatus(): array
{
    Artisan::call('chatom:schema:status', ['--json' => true]);

    return array_column(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'state', 'migration');
}

it('reports the steps of a module that is not enabled as installed-inactive and keeps its table', function (): void {
    $states = inactiveStatus();

    expect($states[INACTIVE_STEP])->toBe('installed-inactive')
        ->and(Schema::hasTable('chatom_attachments'))->toBeTrue()
        ->and(DB::table('migrations')->where('migration', INACTIVE_STEP)->count())->toBe(1);
});

it('does not fail the status command for an installed-inactive step', function (): void {
    expect(Artisan::call('chatom:schema:status', ['--json' => true]))->toBe(0);
});

it('does not flag the table of an inactive module as unexpected in the doctor', function (): void {
    Artisan::call('chatom:schema:doctor', ['--json' => true]);
    $findings = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect(array_filter($findings, static fn (array $finding): bool => $finding['kind'] === 'unexpected-table'))->toBe([]);
});

it('refuses to run a step of a component no enabled module provides and drops nothing', function (): void {
    $runner = app(SchemaStepRunner::class);

    expect(fn () => $runner->up('default', 'attachments', '2026_10_01_000101_create_attachments'))
        ->toThrow(SchemaStateException::class, 'chatom.modules')
        ->and(fn () => $runner->down('default', 'attachments', '2026_10_01_000101_create_attachments'))
        ->toThrow(SchemaStateException::class, 'chatom.modules')
        ->and(Schema::hasTable('chatom_attachments'))->toBeTrue();
});
