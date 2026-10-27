<?php

declare(strict_types=1);

use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Core\Tests\TestCase;
use Chatom\Messages\Internal\Reads\TransactionEventsServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;

uses(TestCase::class);

/** @return array<string, mixed> */
function currentCoreBudget(Application $app): array
{
    $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/packages/core/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    $requirements = $manifest['require'];
    ksort($requirements);
    $tables = [];

    foreach ($app->make(RuntimeDefinitions::class)->compiledSchema->components as $component => $definition) {
        $tables[$component] = $definition['tables'];
        sort($tables[$component]);
    }
    ksort($tables);
    $commands = array_values(array_filter(array_keys(Artisan::all()), static fn (string $command): bool => str_starts_with($command, 'chatom:')));
    sort($commands);
    $configRoots = [];

    foreach ($app->make('config')->all() as $root => $config) {
        if ($root === 'chatom' || str_starts_with($root, 'chatom-')) {
            $configRoots[$root] = array_keys($config);
            sort($configRoots[$root]);
        }
    }
    ksort($configRoots);

    return [
        'runtime_require' => $requirements,
        'providers' => $manifest['extra']['laravel']['providers'],
        'logical_tables' => $tables,
        'commands' => $commands,
        'config_roots' => $configRoots,
    ];
}

test('core budget preserves its recorded surface', function (string $axis): void {
    $expected = json_decode((string) file_get_contents(__DIR__.'/__snapshots__/core-budget.json'), true, flags: JSON_THROW_ON_ERROR);
    $actual = currentCoreBudget($this->app);

    $this->assertSame($expected[$axis], $actual[$axis], 'Core budget changed. An intentional change needs a reviewed snapshot update and an Unreleased entry in packages/core/CHANGELOG.md.');
})->with(['runtime_require', 'providers', 'logical_tables', 'commands', 'config_roots']);

test('core budget is measured with only core providers and schema components', function (): void {
    $budget = currentCoreBudget($this->app);
    $providers = array_values(array_filter(array_keys($this->app->getLoadedProviders()), static fn (string $provider): bool => str_starts_with($provider, 'Chatom\\')));

    // The private transaction hook provider is loaded by core, not Composer discovery.
    // Keep the exact set: optional package providers must still fail this core-only guard.
    expect($providers)->toEqualCanonicalizing([...$budget['providers'], TransactionEventsServiceProvider::class])
        ->and(array_keys($budget['logical_tables']))->toBe(['audit', 'core', 'registry']);
});
