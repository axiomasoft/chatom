<?php

declare(strict_types=1);

use Chatom\Schema\Exceptions\SchemaStateException;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Chatom\Tests\Fixtures\Packages\WithoutPackages;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class, WithoutPackages::class);

/**
 * A component installed earlier whose package is no longer registered keeps its tables, its journal rows and its
 * registry rows. Its steps show up as unregistered, nothing drops them, and a step that has not run yet fails with the
 * hint to register the package.
 */
const INACTIVE_STEP = '2026_10_01_000101_chatom_default_attachments_create_attachments';

beforeEach(function (): void {
    // MySQL DDL commits implicitly: the table outlives the test transaction, so drop what an earlier test of this worker left.
    Schema::dropIfExists('chatom_attachments');
    Schema::create('chatom_attachments', static function (Blueprint $table): void {
        $table->string('id')->primary();
    });
    DB::table('migrations')->insert(['migration' => INACTIVE_STEP, 'batch' => 1]);
    DB::table('chatom_schema_registry')->insert([
        'migration' => INACTIVE_STEP, 'space' => 'default', 'connection' => 'testing', 'component' => 'attachments',
        'step' => '2026_10_01_000101_create_attachments', 'depends_on' => '["core"]', 'tables' => '["chatom_attachments"]',
        'applied_at' => '2026-10-19 10:00:00',
    ]);
});

afterEach(function (): void {
    Schema::dropIfExists('chatom_attachments');
});

/** @return array<string, array<string, mixed>> migration => status row */
function unregisteredStatus(): array
{
    Artisan::call('chatom:schema:status', ['--json' => true]);

    return array_column(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), null, 'migration');
}

it('reports the steps of a component whose package is not registered as unregistered and keeps its table', function (): void {
    $row = unregisteredStatus()[INACTIVE_STEP];

    expect($row['state'])->toBe('unregistered')
        ->and($row['space'])->toBe('default')
        ->and($row['component'])->toBe('attachments')
        ->and($row['step'])->toBe('2026_10_01_000101_create_attachments')
        ->and($row['tables'])->toBe(['chatom_attachments'])
        ->and(Schema::hasTable('chatom_attachments'))->toBeTrue()
        ->and(DB::table('migrations')->where('migration', INACTIVE_STEP)->count())->toBe(1)
        ->and(DB::table('chatom_schema_registry')->where('migration', INACTIVE_STEP)->count())->toBe(1);
});

it('does not fail the status command for an unregistered step', function (): void {
    expect(Artisan::call('chatom:schema:status', ['--json' => true]))->toBe(0);
});

it('keeps a journal row that the registry does not know as orphaned', function (): void {
    DB::table('chatom_schema_registry')->where('migration', INACTIVE_STEP)->delete();

    expect(unregisteredStatus()[INACTIVE_STEP]['state'])->toBe('orphaned')
        ->and(Artisan::call('chatom:schema:status', ['--json' => true]))->toBe(1);
});

it('does not flag the table of an unregistered component as unexpected in the doctor and warns about the component', function (): void {
    Artisan::call('chatom:schema:doctor', ['--json' => true]);
    $rows = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect(array_filter($rows, static fn (array $row): bool => $row['kind'] === 'unexpected-table'))->toBe([])
        ->and(array_column(array_filter($rows, static fn (array $row): bool => $row['severity'] === 'warning'), 'finding'))->toBe([
            'SCHEMA_COMPONENT_UNREGISTERED [default] attachments: package not registered; 1 tables kept (chatom_attachments). '.
            'Reinstall the package, or run chatom:schema:uninstall --space=default --component=attachments --force while it is installed.',
        ]);
});

it('refuses to run a step of a component no registered package provides and drops nothing', function (): void {
    $runner = app(SchemaStepRunner::class);

    expect(fn () => $runner->up('default', 'attachments', '2026_10_01_000101_create_attachments'))
        ->toThrow(SchemaStateException::class, 'Register the package')
        ->and(fn () => $runner->down('default', 'attachments', '2026_10_01_000101_create_attachments'))
        ->toThrow(SchemaStateException::class, 'Register the package')
        ->and(Schema::hasTable('chatom_attachments'))->toBeTrue();
});
