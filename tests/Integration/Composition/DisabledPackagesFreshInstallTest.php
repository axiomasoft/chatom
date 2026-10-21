<?php

declare(strict_types=1);

use Chatom\Tests\Fixtures\Packages\WithDisabledPackages;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\Attributes\ResetRefreshDatabaseState;

pest()->group('shared-baseline');
uses(WithDisabledPackages::class);

/**
 * A host that lists installed packages in `chatom.plugins.disabled` before its first migration gets no tables of them
 * and no journal rows; enabling them later applies their real steps.
 */
const FRESH_DISABLED_TABLES = ['chatom_attachments', 'chatom_webhook_endpoints', 'chatom_webhook_deliveries', 'chatom_polls', 'chatom_poll_votes'];

beforeEach(function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);
});

// The schema and journal this test builds differ from the ones the other suites share: they migrate again.
afterEach(function (): void {
    Artisan::call('db:wipe', ['--force' => true]);
    ResetRefreshDatabaseState::run();
});

/** @return list<string> journal rows of the three packages */
function freshDisabledJournal(): array
{
    return DB::table('migrations')
        ->where(static fn ($query) => $query->where('migration', 'like', '%_chatom_default_attachments_%')
            ->orWhere('migration', 'like', '%_chatom_default_webhooks_%')
            ->orWhere('migration', 'like', '%_chatom_default_poll_%'))
        ->pluck('migration')
        ->all();
}

it('migrates a fresh database without the steps of a disabled package', function (): void {
    expect(Artisan::call('migrate'))->toBe(0)
        ->and(freshDisabledJournal())->toBe([])
        ->and(Schema::hasTable('migrations'))->toBeTrue()
        ->and(Schema::hasTable('chatom_channels'))->toBeTrue();

    foreach (FRESH_DISABLED_TABLES as $table) {
        expect(Schema::hasTable($table))->toBeFalse();
    }
});

it('applies the real steps when the packages are enabled afterwards', function (): void {
    expect(Artisan::call('migrate'))->toBe(0);

    $this->rebootWithDisabled([]);

    expect(Artisan::call('chatom:schema:sync'))->toBe(0)
        ->and(Artisan::call('migrate'))->toBe(0)
        ->and(freshDisabledJournal())->not->toBe([]);

    foreach (FRESH_DISABLED_TABLES as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
    }

    Artisan::call('chatom:schema:status', ['--json' => true]);
    $states = array_column(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'state');

    expect(array_unique($states))->toBe(['applied']);

    $journal = DB::table('migrations')->orderBy('migration')->pluck('migration')->all();

    expect(Artisan::call('migrate'))->toBe(0)
        ->and(DB::table('migrations')->orderBy('migration')->pluck('migration')->all())->toBe($journal);
});
