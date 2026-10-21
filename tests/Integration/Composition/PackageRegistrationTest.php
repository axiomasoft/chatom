<?php

declare(strict_types=1);

use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Plugins\Plugins;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

/**
 * Registered = installed: every first-party provider is in the plugin list. A package that `chatom.plugins.disabled`
 * names is out of the compiled graph, its steps report as `unregistered`, its data stays, and registering it again
 * finds the tables and adds no journal row.
 */
const PACKAGE_REGISTRATION_IDS = [
    'chatom.attachments',
    'chatom.voice-message',
    'chatom.poll',
    'chatom.webhooks',
    'chatom.forum',
];

it('lists every installed first-party package as registered', function (): void {
    $ids = array_map(static fn (string $class): string => (new $class)->manifest()->id, Plugins::registered(app()));

    expect($ids)->toContain(...PACKAGE_REGISTRATION_IDS);
});

/** @return array<string, array<string, mixed>> migration => status row */
function packageRegistrationStatus(): array
{
    Artisan::call('chatom:schema:status', ['--json' => true]);

    return array_column(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), null, 'migration');
}

it('reports a disabled package as unregistered, keeps its data and finds it again without a new step', function (): void {
    $journal = DB::table('migrations')->orderBy('migration')->pluck('migration')->all();
    $steps = array_keys(array_filter(packageRegistrationStatus(), static fn (array $row): bool => $row['component'] === 'webhooks'));
    $tables = array_values(array_unique(array_merge(...DB::table('chatom_schema_registry')->where('component', 'webhooks')->pluck('tables')->map(static fn (string $json): array => json_decode($json, true, flags: JSON_THROW_ON_ERROR))->all())));

    expect($steps)->not->toBe([])
        ->and($tables)->not->toBe([]);

    ChatomConfig::set('chatom.plugins.disabled', ['chatom.webhooks']);
    $status = packageRegistrationStatus();

    expect(array_unique(array_map(static fn (string $step): mixed => $status[$step]['state'], $steps)))->toBe(['unregistered'])
        ->and(Artisan::call('chatom:schema:status', ['--json' => true]))->toBe(0)
        ->and(Artisan::call('migrate'))->toBe(0)
        ->and(DB::table('migrations')->orderBy('migration')->pluck('migration')->all())->toBe($journal);

    foreach ($tables as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
    }

    ChatomConfig::set('chatom.plugins.disabled', []);
    $registered = packageRegistrationStatus();

    expect(array_unique(array_map(static fn (string $step): mixed => $registered[$step]['state'], $steps)))->toBe(['applied'])
        ->and(Artisan::call('migrate'))->toBe(0)
        ->and(DB::table('migrations')->orderBy('migration')->pluck('migration')->all())->toBe($journal);
});
