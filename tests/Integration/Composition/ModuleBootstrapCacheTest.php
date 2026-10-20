<?php

declare(strict_types=1);

use Chatom\Tests\Arch\Support\OwnersCatalogue;
use Chatom\Tests\Support\AllModulesProvider;
use Chatom\Tests\Support\Bootstrap\HostApplication;
use Illuminate\Filesystem\Filesystem;

/**
 * O3.6 (D8, p3-relocation pairs (b) and (d)): activation in a real host bootstrap, not in the Testbench container of
 * the suite. Each case builds a Laravel skeleton (HostApplication) with providers from package discovery or an explicit
 * `bootstrap/providers.php` under `dont-discover: ['*']`, and boots it in its own process before and after
 * `php artisan optimize` (config:cache, route:cache, chatom:optimize). Uncached and cached hosts, and both provider
 * paths, register the same Chatom routes, commands, config roots, bindings, listeners, migration paths and plugin
 * graph; a module registers exactly when `chatom.modules` lists it. Toggling a module and rebuilding leaves nothing
 * stale behind and changes the definitions fingerprint.
 */
/** @return list<string> */
function bootstrapModuleOwners(): array
{
    return array_map(static fn (string $id): string => substr($id, strlen('chatom.')), AllModulesProvider::moduleIds());
}

/** @return array<string, list<string>> dataset name => chatom.modules */
function bootstrapModuleSets(): array
{
    $sets = ['core-only' => []];

    foreach (bootstrapModuleOwners() as $module) {
        $sets[$module] = ["chatom.{$module}"];
    }
    $sets['all'] = array_map(static fn (string $module): string => "chatom.{$module}", bootstrapModuleOwners());

    return $sets;
}

/**
 * The test process: its host name and pid. `scripts/t all` runs the pgsql and mysql containers side by side on the same
 * checkout, where workers of both carry the same pid; the container host name tells them apart.
 */
function bootstrapProcess(): string
{
    return preg_replace('/[^A-Za-z0-9]+/', '', (string) gethostname()).'-'.getmypid();
}

/** A host per test process, so two runs of the suite never share a cache directory. */
function bootstrapHost(string $case, bool $discovery, array $modules): HostApplication
{
    return HostApplication::create($case.'-'.bootstrapProcess(), $discovery, $modules);
}

/**
 * The probe without the two cache flags and the definitions fingerprint: what must not depend on caching.
 *
 * @param  array<string, mixed>  $probe
 * @return array<string, mixed>
 */
function bootstrapRegistered(array $probe): array
{
    return array_diff_key($probe, array_flip(['config_cached', 'routes_cached', 'definitions']));
}

/** fnmatch-style glob of the catalogue (`chatom.forum.*`, `chatom:attachments:*`) as a regular expression. */
function bootstrapGlob(string $glob): string
{
    return '/^'.str_replace('\*', '.*', preg_quote($glob, '/')).'$/';
}

/**
 * What the probe shows of one module owner: its config roots, commands, route names, plugin ids, bindings in its
 * namespaces, listeners naming them and its migration paths.
 *
 * @param  array<string, mixed>  $probe
 * @return array<string, list<string>>
 */
function bootstrapFootprint(array $probe, string $owner): array
{
    $catalogue = OwnersCatalogue::repository();
    $matches = static function (array $values, array $globs): array {
        $found = [];

        foreach ($values as $value) {
            foreach ($globs as $glob) {
                if (preg_match(bootstrapGlob($glob), $value) === 1) {
                    $found[] = $value;
                }
            }
        }

        return array_values(array_unique($found));
    };
    $named = static function (array $values) use ($catalogue, $owner): array {
        return array_values(array_filter($values, static function (string $value) use ($catalogue, $owner): bool {
            foreach ($catalogue->category($owner, 'namespaces') as $namespace) {
                if (str_contains($value, $namespace)) {
                    return true;
                }
            }

            return false;
        }));
    };
    $databases = array_map(
        static fn (string $path): string => $path.'/migrations',
        array_values(array_filter($catalogue->category($owner, 'paths'), static fn (string $path): bool => str_ends_with($path, '/database'))),
    );
    $routeNames = array_map(static fn (string $route): string => strtok($route, ' '), $probe['routes']);

    return [
        'config' => array_values(array_intersect($probe['config'], $catalogue->category($owner, 'config'))),
        'commands' => $matches($probe['commands'], $catalogue->category($owner, 'commands')),
        'routes' => $matches($routeNames, $catalogue->category($owner, 'routes')),
        'plugins' => array_values(array_intersect($probe['graph'], $catalogue->category($owner, 'plugin-ids'))),
        'bindings' => $named($probe['bindings']),
        'listeners' => $named($probe['listeners']),
        'migrations' => array_values(array_intersect($probe['migrations'], $databases)),
    ];
}

/**
 * Active modules show every declared config root, command, route glob, plugin id and migration path; inactive ones
 * show nothing at all.
 *
 * @param  array<string, mixed>  $probe
 * @param  list<string>  $modules
 */
function expectModulesActive(array $probe, array $modules, string $context): void
{
    $catalogue = OwnersCatalogue::repository();

    foreach (bootstrapModuleOwners() as $owner) {
        $footprint = bootstrapFootprint($probe, $owner);

        if (! in_array("chatom.{$owner}", $modules, true)) {
            expect(array_filter($footprint))->toBe([], "{$context}: inactive {$owner} left a footprint");

            continue;
        }

        expect($footprint['plugins'])->toBe($catalogue->category($owner, 'plugin-ids'), "{$context}: {$owner} plugin")
            ->and($footprint['config'])->toEqualCanonicalizing($catalogue->category($owner, 'config'), "{$context}: {$owner} config roots");

        foreach ($catalogue->category($owner, 'commands') as $glob) {
            expect(preg_grep(bootstrapGlob($glob), $footprint['commands']))->not->toBe([], "{$context}: {$owner} command {$glob}");
        }

        foreach ($catalogue->category($owner, 'routes') as $glob) {
            expect(preg_grep(bootstrapGlob($glob), $footprint['routes']))->not->toBe([], "{$context}: {$owner} route {$glob}");
        }
        $databases = array_filter($catalogue->category($owner, 'paths'), static fn (string $path): bool => str_ends_with($path, '/database'));
        expect(count($footprint['migrations']))->toBe(count($databases), "{$context}: {$owner} migration path");
    }

    $offered = array_map(static fn (string $module): string => "chatom.{$module}", bootstrapModuleOwners());
    sort($offered);
    expect($probe['offered'])->toBe($offered, "{$context}: every installed module offers itself");
}

afterEach(function (): void {
    foreach (glob(dirname(__DIR__, 3).'/'.HostApplication::ROOT.'/*-'.bootstrapProcess()) ?: [] as $directory) {
        (new Filesystem)->deleteDirectory($directory);
    }
});

it('registers the same modules uncached and cached, with and without package discovery', function (array $modules): void {
    $probes = [];

    foreach (['explicit' => false, 'discovery' => true] as $mode => $discovery) {
        $host = bootstrapHost(($modules === [] ? 'core-only' : str_replace('chatom.', '', implode('+', $modules))).'-'.$mode, $discovery, $modules);
        $uncached = $host->probe();
        $host->artisan('optimize');
        $cached = $host->probe();

        expect([$uncached['config_cached'], $uncached['routes_cached'], $uncached['definitions']])->toBe([false, false, null], "{$mode}: fresh host is uncached")
            ->and([$cached['config_cached'], $cached['routes_cached']])->toBe([true, true], "{$mode}: optimize cached config and routes")
            ->and($cached['definitions'])->toBeString("{$mode}: chatom:optimize wrote the definitions cache")
            ->and(bootstrapRegistered($cached))->toBe(bootstrapRegistered($uncached), "{$mode}: cached host differs from uncached");

        expectModulesActive($uncached, $modules, $mode);
        $probes[$mode] = bootstrapRegistered($uncached);
    }

    expect($probes['discovery'])->toBe($probes['explicit'], 'package discovery and an explicit provider list register the same');
})->with(array_map(static fn (array $modules): array => [$modules], bootstrapModuleSets()));

it('rebuilds without stale routes, commands or listeners when a module is disabled and enabled again', function (bool $discovery): void {
    $all = bootstrapModuleSets()['all'];
    $host = bootstrapHost('toggle-'.($discovery ? 'discovery' : 'explicit'), $discovery, $all);
    $host->artisan('optimize');
    $enabled = $host->probe();
    expectModulesActive($enabled, $all, 'enabled');

    // A config change alone is not seen by a cached host: it keeps serving the cached state as a whole (D8: a change
    // of chatom.modules requires the rebuild), never a mix of new config and old routes.
    $host->modules([]);
    expect(bootstrapRegistered($host->probe()))->toBe(bootstrapRegistered($enabled), 'cached host before the rebuild');

    $host->artisan('optimize');
    $disabled = $host->probe();
    expectModulesActive($disabled, [], 'disabled');
    expect($disabled['definitions'])->toBeString()->not->toBe($enabled['definitions'], 'definitions fingerprint follows chatom.modules');

    $reference = bootstrapHost('toggle-reference', $discovery, []);
    expect(bootstrapRegistered($disabled))->toBe(bootstrapRegistered($reference->probe()), 'disabled host equals a fresh core-only host');

    $host->modules($all);
    $host->artisan('optimize');
    $again = $host->probe();
    expect(bootstrapRegistered($again))->toBe(bootstrapRegistered($enabled), 're-enabled host equals the first enabled one')
        ->and($again['definitions'])->toBe($enabled['definitions'], 're-enabled definitions fingerprint');

    $host->artisan('optimize:clear');
    $cleared = $host->probe();
    expect([$cleared['config_cached'], $cleared['routes_cached'], $cleared['definitions']])->toBe([false, false, null])
        ->and(bootstrapRegistered($cleared))->toBe(bootstrapRegistered($enabled), 'optimize:clear host equals the cached one');
})->with(['explicit providers' => false, 'package discovery' => true]);
