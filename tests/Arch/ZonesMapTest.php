<?php

declare(strict_types=1);

use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Fixtures\Architecture\TestPlacement;
use ChatomTooling\Quality\ZoneMap;
use Symfony\Component\Process\Process;

/*
 * tests/zones.json routes tests to zones: Pest groups and `scripts/t --changed`. The map must not go stale: a path that
 * no longer exists selects nothing, and a file in no zone is never selected. These checks prove that the map classifies
 * every file and every package import. They do not prove it is complete about behaviour: container bindings, events,
 * configuration and the shared schema couple zones without an import (tests/README.md says so).
 */

require_once dirname(__DIR__, 2).'/scripts/quality/ZoneMap.php';
require_once dirname(__DIR__).'/Fixtures/Architecture/TestPlacement.php';

it('keeps package behavior in own suites and explains every retained root zone', function (): void {
    $proofObservations = [];
    $root = dirname(__DIR__, 2);
    $reasons = json_decode((string) file_get_contents($root.'/tests/Fixtures/Architecture/root-test-reasons.json'), true, flags: JSON_THROW_ON_ERROR);

    expect(ConformanceProofControl::observeFindings(TestPlacement::errors($root, ZoneMap::load($root), $reasons), $proofObservations, 'attempt-1'))->toBe([]);
    ConformanceProofControl::verifyFindings('tests/Arch/ZonesMapTest.php::keeps package behavior in own suites and explains every retained root zone', 'owning-detector-findings/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

/** @return list<string> */
function zoneMapPhpFiles(string $root, string $directory): array
{
    if (! is_dir("{$root}/{$directory}")) {
        return [];
    }

    $files = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$directory}", FilesystemIterator::SKIP_DOTS)) as $file) {
        if (str_ends_with($file->getPathname(), '.php')) {
            $files[] = substr($file->getPathname(), strlen($root) + 1);
        }
    }

    sort($files);

    return $files;
}

/** @return list<string> every test file of the repository: the root suite and the suites of the packages */
function zoneMapTestFiles(string $root): array
{
    $files = [];

    foreach (['tests', ...array_map(fn (string $path): string => substr($path, strlen($root) + 1), (glob("{$root}/packages/*/tests", GLOB_ONLYDIR) ?: []))] as $directory) {
        foreach (zoneMapPhpFiles($root, $directory) as $file) {
            if (str_ends_with($file, 'Test.php') && ! str_contains($file, '/Fixtures/') && ! str_contains($file, '/Support/')) {
                $files[] = $file;
            }
        }
    }

    return $files;
}

/** @return array<string, string> package zone => PSR-4 namespace prefix, from the composer.json of each package */
function zoneMapNamespaces(string $root): array
{
    $namespaces = [];

    foreach (glob("{$root}/packages/*/composer.json") ?: [] as $manifest) {
        $package = basename(dirname($manifest));
        $psr4 = json_decode((string) file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR)['autoload']['psr-4'] ?? [];

        foreach ($psr4 as $prefix => $path) {
            $namespaces[$package] = rtrim($prefix, '\\');
        }
    }

    return $namespaces;
}

it('keeps every path of the map', function (): void {
    $root = dirname(__DIR__, 2);
    $map = ZoneMap::load($root);
    $missing = [];

    $exists = function (string $path) use ($root): bool {
        return str_contains($path, '*') ? (glob("{$root}/{$path}") ?: []) !== [] : file_exists("{$root}/{$path}");
    };

    foreach ($map->zones as $name => $zone) {
        foreach ([...$zone['src'], ...$zone['tests']] as $path) {
            $exists($path) || $missing[] = "{$name}: {$path}";
        }
    }

    foreach ([...$map->database, ...$map->global] as $path) {
        $exists($path) || $missing[] = $path;
    }

    expect($missing)->toBe([]);
});

it('gives every test file of the repository to a zone', function (): void {
    $root = dirname(__DIR__, 2);
    $map = ZoneMap::load($root);
    $unassigned = array_values(array_filter(zoneMapTestFiles($root), fn (string $file): bool => $map->zoneOfTest($file) === null));

    expect($unassigned)->toBe([]);
});

it('gives every package a zone that owns its source', function (): void {
    $root = dirname(__DIR__, 2);
    $map = ZoneMap::load($root);
    $unowned = [];

    foreach (glob("{$root}/packages/*", GLOB_ONLYDIR) ?: [] as $directory) {
        $package = basename($directory);

        if ($map->isIgnored("packages/{$package}")) {
            continue;
        }

        if (is_dir("{$directory}/src") && $map->zoneOfSource("packages/{$package}/src/Any.php") !== $package) {
            $unowned[] = "packages/{$package}";
        }

        if (is_dir("{$directory}/tests") && $map->zoneOfTest("packages/{$package}/tests/AnyTest.php") !== $package) {
            $unowned[] = "packages/{$package}/tests";
        }
    }

    expect($unowned)->toBe([]);
});

it('classifies every tracked file as a zone path, harness or ignored', function (): void {
    $root = dirname(__DIR__, 2);
    $git = new Process(['git', 'ls-files', '-z'], $root);
    $git->run();

    if (! $git->isSuccessful()) {
        $this->markTestSkipped('Needs a git checkout: git ls-files failed here.');
    }

    $map = ZoneMap::load($root);
    $unclassified = [];

    foreach (array_filter(explode("\0", $git->getOutput())) as $file) {
        if ($map->isHarness($file) || $map->isIgnored($file) || $map->zoneOfTest($file) !== null || $map->zoneOfSource($file) !== null) {
            continue;
        }

        $unclassified[] = $file;
    }

    // Report directories, not thousands of files: the first path segments that nothing classifies.
    $directories = array_values(array_unique(array_map(fn (string $file): string => implode('/', array_slice(explode('/', $file), 0, 2)), $unclassified)));
    sort($directories);

    expect($directories)->toBe([]);
});

it('lets a zone use only existing zones and never itself', function (): void {
    $zones = ZoneMap::load(dirname(__DIR__, 2))->zones;
    $broken = [];

    foreach ($zones as $name => $zone) {
        foreach ($zone['uses'] as $used) {
            if (! isset($zones[$used]) || $used === $name) {
                $broken[] = "{$name} uses {$used}";
            }
        }
    }

    expect($broken)->toBe([]);
});

it('declares every package a zone imports in its uses', function (): void {
    $root = dirname(__DIR__, 2);
    $map = ZoneMap::load($root);
    $namespaces = zoneMapNamespaces($root);
    // `Chatom\` is core; a longer prefix (Chatom\Forum) belongs to its own package.
    $own = array_filter($namespaces, fn (string $prefix): bool => $prefix !== 'Chatom');
    $understated = [];
    $files = [];

    foreach (zoneMapTestFiles($root) as $file) {
        $zone = $map->zoneOfTest($file);

        if ($zone === null) {
            continue;
        }

        $files[$zone][] = $file;
    }

    foreach ($map->zones as $name => $zone) {
        $paths = [...($files[$name] ?? [])];

        foreach ($zone['src'] as $path) {
            // A package's code is its src/: the manifests and tool configuration beside it name classes without using them.
            $code = preg_match('#^packages/[a-z-]+$#', $path) === 1 ? "{$path}/src" : $path;

            foreach (zoneMapPhpFiles($root, $code) as $file) {
                if (! str_contains($file, '/tests/') && $map->zoneOfSource($file) === $name) {
                    $paths[] = $file;
                }
            }
        }

        foreach (array_unique($paths) as $file) {
            preg_match_all('/\bChatom\\\\([A-Za-z]+)\\\\/', (string) file_get_contents("{$root}/{$file}"), $matches);

            foreach (array_unique($matches[1]) as $segment) {
                $package = array_search('Chatom\\'.$segment, $own, true);

                if ($package !== false && $package !== $name && ! in_array($package, $zone['uses'], true)) {
                    $understated["{$name} imports {$package}"][] = $file;
                }
            }
        }
    }

    expect(array_map(fn (array $files): string => $files[0].(count($files) > 1 ? ' and '.(count($files) - 1).' more' : ''), $understated))->toBe([]);
});

it('puts every test that boots the Chatom TestCase into the database slice', function (): void {
    $root = dirname(__DIR__, 2);
    $map = ZoneMap::load($root);
    $outside = [];

    foreach (zoneMapTestFiles($root) as $file) {
        $source = (string) file_get_contents("{$root}/{$file}");
        $bootsDatabase = preg_match('/^use (Chatom\\\\Tests\\\\TestCase|[A-Za-z\\\\]+\\\\(RefreshDatabase|DatabaseMigrations));$/m', $source) === 1;

        if ($bootsDatabase && ! $map->isDatabase($file)) {
            $outside[] = $file;
        }
    }

    expect($outside)->toBe([]);
});

it('documents every zone in tests/README.md', function (): void {
    $root = dirname(__DIR__, 2);
    $readme = (string) file_get_contents("{$root}/tests/README.md");
    $undocumented = array_values(array_filter(array_keys(ZoneMap::load($root)->zones), fn (string $zone): bool => ! str_contains($readme, "`{$zone}`")));

    expect($undocumented)->toBe([]);
});
