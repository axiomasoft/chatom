<?php

declare(strict_types=1);

use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Core\Tests\TestCase;
use Chatom\Messages\Internal\Reads\TransactionEventsServiceProvider;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;

uses(TestCase::class);

require_once dirname(__DIR__, 2).'/scripts/measure-package-budgets.php';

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

test('core and Forum retain the immutable measured artifact baseline', function (): void {
    $root = dirname(__DIR__, 2);
    $read = static fn ($path): array => json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    $base = $read($root.'/tests/Fixtures/Budgets/package-artifacts.json');
    // Fresh archive capture/verification belongs to measure-package-budgets.php --check.
    // Ordinary CI must exercise the frozen contract without machine-local var artifacts.
    expect($base['input_sha'])->toBe('17168c71241ac8c9724748117a4cb78b5f6cd15b')
        ->and($base['source_tree'])->toBe('1e838892e05e90c904bf48ae0907f45e306f729fcd1370b09f923154aa112ebf')
        ->and(packageBudgetCompare($base, $base, []))->toBe([]);
    foreach (['core-only', 'forum'] as $profile) {
        $axes = $base['profiles'][$profile]['deterministic'];
        foreach (['route_count', 'graph_bytes', 'autoload_count', 'php_core_compressed_bytes', 'php_core_unpacked_bytes', 'php_core_files', 'npm_compressed_bytes', 'npm_unpacked_bytes', 'npm_files'] as $axis) {
            expect($axes[$axis])->toBeInt()->toBeGreaterThan(0);
        }
        expect(array_keys($axes['logical_tables']))->toContain('core')
            ->and($axes['logical_tables']['core'])->toContain('reactions', 'pins', 'mentions');
        expect(packageBudgetObservation($base['profiles'][$profile]['observation'], null)['verdict'])->toBe('INCONCLUSIVE');
    }
    expect($base['profiles']['forum']['deterministic']['route_count'])->toBeGreaterThan($base['profiles']['core-only']['deterministic']['route_count']);
    $findings = packageBudgetCompare($base, $base, []);
    ConformanceProofControl::verify('tests/Arch/CoreBudgetTest.php::core and Forum retain the immutable measured artifact baseline', 'artifact-budget/v1', ['input_sha' => $base['input_sha'], 'source_tree' => $base['source_tree'], 'deterministic' => array_map(static fn ($profile): array => array_intersect_key($profile['deterministic'], array_flip(['route_count', 'graph_bytes', 'autoload_count', 'php_core_compressed_bytes', 'php_core_unpacked_bytes', 'php_core_files', 'npm_compressed_bytes', 'npm_unpacked_bytes', 'npm_files', 'logical_tables'])), $base['profiles']), 'findings' => $findings, 'outcome' => $findings === [] ? 'accepted' : 'rejected', 'diagnostic' => implode("\n", $findings)]);

});

test('Forum paired observations preserve actual source identities and never turn timings into qualified budgets', function (): void {
    $root = dirname(__DIR__, 2);
    $directory = $root.'/tests/Fixtures/Budgets/forum-local-pair-20261029';
    $bundle = json_decode(file_get_contents($directory.'/bundle.json'), true, flags: JSON_THROW_ON_ERROR);
    $observations = json_decode(file_get_contents($root.'/tests/Fixtures/Budgets/forum-observations.json'), true, flags: JSON_THROW_ON_ERROR);
    $prior = json_decode(file_get_contents($root.'/'.$observations['prior_receipt']), true, flags: JSON_THROW_ON_ERROR);
    $pairFindings = packageBudgetForumPair($bundle, $directory);
    expect($pairFindings)->toBe([])
        ->and($bundle['sources']['base']['source_sha'])->toBe('82af55d5be9928b2a8f4a4775c161b43b4fb90ad')
        ->and($bundle['sources']['candidate']['source_sha'])->toBe('1f4e1910abb6075226817ae7d31433c2ae7a1200')
        ->and($observations['paired_bundle_digest'])->toBe($bundle['digest'])
        ->and($bundle['protocol']['timing_threshold'])->toBeNull();
    $axes = [];
    foreach (['latency', 'lag', 'rerank', 'backlog'] as $axis) {
        $axes[$axis] = ['verdict' => $observations[$axis]['verdict'], 'base_samples' => count($observations[$axis]['samples']['base']),
            'candidate_samples' => count($observations[$axis]['samples']['candidate']), 'prior_verdict' => $prior[$axis]['verdict'], 'prior_samples' => count($prior[$axis]['samples'])];
        expect($observations[$axis]['verdict'])->toBe('OBSERVED')
            ->and($observations[$axis]['samples']['base'])->toHaveCount(3)
            ->and($observations[$axis]['samples']['candidate'])->toHaveCount(3)
            ->and($prior[$axis]['verdict'])->toBe('INCONCLUSIVE')
            ->and($prior[$axis]['samples'])->toBe([]);
    }
    ConformanceProofControl::verify('tests/Arch/CoreBudgetTest.php::Forum paired observations preserve actual source identities and never turn timings into qualified budgets', 'forum-paired-observations/v1',
        ['findings' => $pairFindings, 'base_sha' => $bundle['sources']['base']['source_sha'], 'candidate_sha' => $bundle['sources']['candidate']['source_sha'],
            'bundle_digest' => $bundle['digest'], 'timing_threshold' => $bundle['protocol']['timing_threshold'], 'axes' => $axes,
            'outcome' => $pairFindings === [] ? 'accepted' : 'rejected', 'diagnostic' => implode("\n", $pairFindings)], $this->dataName() === '' ? null : $this->dataName());
});

test('Forum calibrated timing receipt replays real raw A/A and A/B evidence with the approved five percent policy', function (): void {
    $root = dirname(__DIR__, 2);
    $record = json_decode(file_get_contents($root.'/tests/Fixtures/Budgets/forum-timing-20261029.json'), true, flags: JSON_THROW_ON_ERROR);
    $archive = $root.'/'.$record['archive']['path'];
    expect(hash_file('sha256', $archive))->toBe($record['archive']['sha256'])
        ->and($record['threshold'])->toBe(0.05)
        ->and($record['qualified_source'])->toBeFalse();
    $directory = $root.'/var/quality/forum-timing-replay-'.bin2hex(random_bytes(6));
    mkdir($directory, 0755, true);
    $replays = [];

    try {
        (new PharData($archive))->extractTo($directory);
        $calibrationPath = $directory.'/'.$record['calibration']['bundle'];
        foreach (['calibration', 'comparison'] as $kind) {
            $path = $directory.'/'.$record[$kind]['bundle'];
            $bundle = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            $result = packageBudgetForumTiming($bundle, dirname($path), $kind === 'comparison' ? $calibrationPath : null);
            expect($bundle['digest'])->toBe($record[$kind]['digest'])
                ->and($result)->toEqual($record[$kind]['result'])
                ->and($result['exit'])->toBe(0)
                ->and($bundle['sources']['base']['source_sha'])->toBe($record['base_sha']);
            $replays[$kind] = ['digest' => $bundle['digest'], 'base_sha' => $bundle['sources']['base']['source_sha'], 'result' => $result];
            foreach ($result['metrics'] as $metric) {
                expect($metric['status'])->toBe('PASS')
                    ->and($metric['samples']['base'])->toHaveCount(7)
                    ->and($metric['samples']['candidate'])->toHaveCount(7);
            }
        }
    } finally {
        (new Filesystem)->deleteDirectory($directory);
    }
    $failed = array_filter($replays, static fn (array $replay): bool => $replay['result']['exit'] !== 0);
    ConformanceProofControl::verify('tests/Arch/CoreBudgetTest.php::Forum calibrated timing receipt replays real raw A/A and A/B evidence with the approved five percent policy', 'forum-timing-replay/v1',
        [...$replays, 'threshold' => $record['threshold'], 'outcome' => $failed === [] ? 'accepted' : 'rejected',
            'diagnostic' => implode("\n", array_map(static fn (array $replay): string => implode("\n", $replay['result']['errors']), $failed))], $this->dataName() === '' ? null : $this->dataName());
});
