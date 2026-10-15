<?php

declare(strict_types=1);

use Chatom\Tests\Arch\Support\ApiSurface;
use Chatom\Tests\Arch\Support\OwnersCatalogue;
use Chatom\Tests\Arch\Support\OwnershipGuards;
use ChatomTooling\Quality\MutationPlan;
use Nette\Neon\Neon;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 2).'/scripts/quality/MutationPlan.php';

/**
 * O3.4 (p3-relocation#negative-controls): a guard that never failed is not proven. Each case N1–N12 overlays one
 * injected violation (tests/Arch/fixtures/ownership-violations/N<k>, files at repository-relative paths) onto the real
 * declared tree and expects the owning guard to name exactly that file; the live tree passes every guard. A control
 * that stops failing is a hole in its guard: fix the guard, never the fixture.
 *
 * The second half proves nothing is skipped silently: phpunit `<source>`, phpstan paths, the mutation inventory,
 * the test zones and the catalogue generators cover exactly the source roots the ownership catalogue declares.
 */
const OWNERSHIP_VIOLATIONS = __DIR__.'/fixtures/ownership-violations';

/** @return array<string, string> */
function ownershipOverlay(string $case): array
{
    return OwnershipGuards::overlay(OWNERSHIP_VIOLATIONS.'/'.$case);
}

function ownershipRoot(): string
{
    return dirname(__DIR__, 2);
}

/** @return list<string> repository-relative src roots of the catalogue */
function ownershipSourceRoots(): array
{
    $roots = array_map(static fn (string $path): string => substr($path, strlen(ownershipRoot()) + 1), array_values(OwnersCatalogue::repository()->sourceRoots()));
    sort($roots);

    return $roots;
}

/** @return array{0: int|null, 1: string} exit code and output of `node scripts/js-ownership.mjs [args]` */
function ownershipJs(string ...$arguments): array
{
    $process = new Process(['node', 'scripts/js-ownership.mjs', ...$arguments], ownershipRoot());
    $process->run();

    return [$process->getExitCode(), $process->getOutput().$process->getErrorOutput()];
}

test('the declared tree passes every ownership guard', function (): void {
    expect(OwnershipGuards::scan(OwnersCatalogue::repository()))->toBe([])
        ->and(OwnershipGuards::planReferences(ownershipRoot()))->toBe([])
        ->and(ApiSurface::fromRoot(ownershipRoot())->violations())->toBe([]);

    [$exit, $output] = ownershipJs();
    expect($exit)->toBe(0, $output);
});

test('every negative control of the catalogue has its fixture', function (): void {
    $cases = array_map('basename', glob(OWNERSHIP_VIOLATIONS.'/N*', GLOB_ONLYDIR) ?: []);
    natsort($cases);

    expect(array_values($cases))->toBe(array_map(static fn (int $n): string => "N{$n}", range(1, 12)));
});

test('negative control: the owning PHP guard names the injected file', function (string $case, array $expected): void {
    $overlay = ownershipOverlay($case);
    $hits = OwnershipGuards::scan(OwnersCatalogue::repository(), $overlay);

    foreach ($expected as [$guard, $file, $detail]) {
        $found = array_filter($hits, static fn (array $hit): bool => $hit['guard'] === $guard && $hit['file'] === $file && str_contains($hit['detail'], $detail));
        expect($found)->not->toBe([], "{$case}: {$guard} did not report {$file} ({$detail}); hits: ".json_encode($hits));
    }

    // The overlay adds violations only: nothing of the real tree turns red with it.
    expect(array_values(array_diff(array_unique(array_column($hits, 'file')), array_keys($overlay))))->toBe([]);
})->with([
    'N1 module ↔ module import' => ['N1', [['import', 'packages/core/modules/poll/src/Internal/InjectedSiblingImport.php', 'module poll imports sibling forum']]],
    'N2 core → module import' => ['N2', [['import', 'packages/core/src/Messages/Internal/InjectedModuleImport.php', 'core imports module attachments']]],
    'N3 core names a module class' => ['N3', [['string-fqcn', 'packages/core/src/Plugins/Internal/InjectedModuleString.php', 'names forum class Chatom\\Forum\\ForumPlugin']]],
    'N4 plugin id of another owner' => ['N4', [
        ['plugin-id', 'packages/core/modules/poll/src/Internal/InjectedPluginId.php', 'chatom.forum of forum'],
        ['plugin-id', 'packages/core/src/Plugins/Internal/InjectedCorePluginId.php', 'chatom.webhooks of webhooks'],
    ]],
    'N5 foreign config root' => ['N5', [['config-root', 'packages/core/modules/forum/src/Internal/InjectedForeignConfig.php', 'chatom-webhooks.delivery.timeout_seconds of webhooks']]],
    'N6 foreign table' => ['N6', [
        ['table', 'packages/core/modules/forum/src/Internal/InjectedForeignTable.php', 'uses table polls of poll'],
        ['table', 'packages/core/modules/poll/src/Internal/Schema/Steps/V1/InjectedAlterCore.php', 'schema step changes table messages of core'],
    ]],
    'N7 foreign route name' => ['N7', [['route', 'packages/core/modules/attachments/routes/injected.php', 'chatom.forum.topics.injected outside the routes of attachments']]],
    'N9 second copy of a FQCN' => ['N9', [
        ['classmap', 'packages/core/src/Poll/PollPlugin.php', 'Chatom\\Poll\\PollPlugin is declared twice'],
        ['classmap', 'packages/core/src/Poll/PollPlugin.php', 'of owner poll in a file of core'],
    ]],
    'N11 provider with $bindings' => ['N11', [['provider', 'packages/core/modules/poll/src/InjectedServiceProvider.php', 'declares $bindings']]],
]);

test('negative control N8: the JS guard reports a sibling source import and a headless leak', function (): void {
    [$exit, $output] = ownershipJs('--overlay', OWNERSHIP_VIOLATIONS.'/N8');

    expect($exit)->toBe(1, $output)
        ->and($output)->toContain('packages/core/modules/poll/js/vue/injectedSibling.ts: relative import "../../../forum/js/core/index" leaves poll (into forum)')
        ->and($output)->toContain('packages/core/js/core/injectedLeak.ts: core imports module poll through "@axiomasoft/chatom/poll/vue"')
        ->and($output)->toContain('packages/core/js/core/injectedLeak.ts: headless entry of core imports "vue"');
});

test('negative control N10: publication follows location', function (): void {
    $src = OWNERSHIP_VIOLATIONS.'/N10/packages/core/modules/poll/src';
    $classes = ['Chatom\\Poll\\Internal\\InjectedPublished' => $src.'/Internal/InjectedPublished.php', 'Chatom\\Poll\\Data\\InjectedUnclassified' => $src.'/Data/InjectedUnclassified.php'];
    $loader = static function (string $class) use ($classes): void {
        if (isset($classes[$class])) {
            require_once $classes[$class];
        }
    };
    spl_autoload_register($loader);

    try {
        expect((new ApiSurface(ownershipRoot(), ['poll' => $src]))->violations())->toBe([
            'R1 Chatom\\Poll\\Internal\\InjectedPublished internal type carries #[Api]',
            'R2 Chatom\\Poll\\Data\\InjectedUnclassified unclassified',
        ]);
    } finally {
        spl_autoload_unregister($loader);
    }
});

test('negative control N12: tests, scripts and CI neither read the plan nor regenerate from it', function (): void {
    $hits = OwnershipGuards::planReferences(ownershipRoot(), ownershipOverlay('N12'));
    $files = array_map(static fn (array $hit): string => explode(':', $hit['file'])[0], $hits);

    expect(array_values(array_unique($files)))->toEqualCanonicalizing(['.github/workflows/injected.yml', 'scripts/injected-plan-reader.php', 'tests/Fixtures/Injected/provenance.json']);
});

test('phpunit <source> covers exactly the declared source roots', function (): void {
    $directories = static function (string $file): array {
        $xml = simplexml_load_file($file);
        $found = [];

        foreach ($xml === false ? [] : ($xml->xpath('/phpunit/source/include/directory') ?: []) as $directory) {
            $found[] = trim((string) $directory);
        }
        sort($found);

        return $found;
    };
    $core = array_values(array_map(
        static fn (string $root): string => substr($root, strlen('packages/core/')),
        array_filter(ownershipSourceRoots(), static fn (string $root): bool => str_starts_with($root, 'packages/core/')),
    ));
    sort($core);

    expect($directories(ownershipRoot().'/phpunit.xml'))->toBe(ownershipSourceRoots())
        ->and($directories(ownershipRoot().'/packages/core/phpunit.xml'))->toBe($core);
});

test('phpstan analyses every declared source root', function (): void {
    $config = Neon::decode((string) file_get_contents(ownershipRoot().'/phpstan.strict.neon'));
    $paths = array_map(static fn (string $path): string => rtrim($path, '/'), $config['parameters']['paths'] ?? []);

    expect(array_values(array_diff(ownershipSourceRoots(), $paths)))->toBe([]);
});

test('the mutation inventory lists every declared source file exactly once', function (): void {
    $expected = [];

    foreach (ownershipSourceRoots() as $root) {
        foreach (OwnersCatalogue::phpFiles(ownershipRoot().'/'.$root) as $file) {
            $expected[] = substr($file, strlen(ownershipRoot()) + 1);
        }
    }
    sort($expected);
    $inventory = array_keys((new MutationPlan(ownershipRoot()))->inventory());
    sort($inventory);

    expect($inventory)->toBe($expected);
});

test('every declared unit and its tests belong to a test zone and a suite', function (): void {
    $zones = json_decode((string) file_get_contents(ownershipRoot().'/tests/zones.json'), true, flags: JSON_THROW_ON_ERROR)['zones'];
    $within = static fn (string $path, string $key): bool => array_filter($zones, static fn (array $zone): bool => array_filter(
        $zone[$key] ?? [],
        static fn (string $owned): bool => $path === $owned || str_starts_with($path, rtrim($owned, '/').'/'),
    ) !== []) !== [];
    $suites = (string) file_get_contents(ownershipRoot().'/packages/core/phpunit.xml');

    foreach (ownershipSourceRoots() as $root) {
        $unit = dirname($root);
        expect($within($unit, 'src'))->toBeTrue("{$unit} has no zone owning its source");

        if (is_dir(ownershipRoot().'/'.$unit.'/tests')) {
            expect($within($unit.'/tests', 'tests'))->toBeTrue("{$unit}/tests belongs to no zone");

            if (str_starts_with($unit, 'packages/core/modules/')) {
                expect($suites)->toContain('<directory>'.substr($unit, strlen('packages/core/')).'/tests</directory>');
            }
        }
    }
});

test('catalogue generators walk declared roots only and fail on an empty one', function (): void {
    foreach (['generate-api-manifest.php', 'build-contracts.php', 'generate-config-schema.php', 'generate-error-codes.php', 'generate-node-manifest.php', 'generate-data-model-doc.php', 'generate-schema-migrations.php', 'docs/sync-package-docs.php', 'quality-policy.php'] as $script) {
        $source = (string) file_get_contents(ownershipRoot().'/scripts/'.$script);
        expect($source)->toContain('OwnersCatalogue')
            ->and($source)->not->toMatch('#packages/\*/src|modules/\*/src#');
    }

    $empty = sys_get_temp_dir().'/chatom-empty-root-'.bin2hex(random_bytes(4));
    mkdir($empty);

    try {
        expect(fn () => OwnersCatalogue::phpFiles($empty))->toThrow(InvalidArgumentException::class, 'holds no PHP file');
    } finally {
        rmdir($empty);
    }
});
