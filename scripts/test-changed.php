#!/usr/bin/env php
<?php

declare(strict_types=1);

use ChatomTooling\Quality\ZoneMap;

/*
 * Runs only the tests of the zones a change touches and of the zones that depend on them (tests/zones.json).
 * Fast local feedback: it never replaces the full suite (`scripts/t all`) as evidence for a plan or a release.
 * Reached through `scripts/t [engine] --changed`; the options below are those of scripts/t.
 *
 *   --engine=E     sqlite (default) | mysql | pgsql | all: where the selected zones run (scripts/t's engine)
 *   --base=REF     changes since the merge base with REF, besides the working tree
 *   --files=a,b    take the file list from the argument instead of git
 *   --quick        skip the tail zones (regression, performance, golden, consumers)
 *   --db[=LIST]    after the selection on SQLite, run the `database` slice of the selected zones on mysql, pgsql or
 *                  LIST (comma-separated); only with engine sqlite
 *   --db=auto      the same on pgsql, but only when a changed file touches the database layer (a migration, a schema
 *                  or database directory, or code that uses Illuminate\Database, DB:: or Schema::); a code-only change
 *                  stays on SQLite
 *   --dry-run      print the selection and the commands, run nothing
 *   -j N, --keep   forwarded to scripts/t
 *   --             everything after is passed to every Pest run (for example --filter=Name)
 *
 * A change to the test harness (Pest.php, TestCase, fixtures, composer files, the runners) selects nothing and exits 2:
 * only the full suite is a safe answer there. So does a file that no zone, harness or ignore path classifies. Changes
 * that only touch ignored paths (plans, notes) run nothing and say so.
 */

$root = dirname(__DIR__);
require_once __DIR__.'/quality/ZoneMap.php';

$options = ['engine' => 'sqlite', 'base' => null, 'files' => null, 'quick' => false, 'dry-run' => false, 'db' => null, 'jobs' => null, 'keep' => false];
$passthrough = [];
$arguments = array_slice($argv, 1);

while ($arguments !== []) {
    $argument = array_shift($arguments);

    if ($argument === '--') {
        $passthrough = $arguments;

        break;
    }

    if (preg_match('/^--(engine|base|files)=(.+)$/', $argument, $match) === 1) {
        $options[$match[1]] = $match[1] === 'files' ? explode(',', $match[2]) : $match[2];
    } elseif ($argument === '--db' || str_starts_with($argument, '--db=')) {
        $options['db'] = match ($argument) {
            '--db' => ['mysql', 'pgsql'],
            '--db=auto' => 'auto',
            default => explode(',', substr($argument, 5)),
        };
    } elseif ($argument === '-j' && $arguments !== []) {
        $options['jobs'] = array_shift($arguments);
    } elseif (preg_match('/^-j(\d+)$/', $argument, $match) === 1) {
        $options['jobs'] = $match[1];
    } elseif (in_array($argument, ['--quick', '--dry-run', '--keep'], true)) {
        $options[substr($argument, 2)] = true;
    } else {
        fwrite(STDERR, "Unknown option: {$argument}\n");
        exit(64);
    }
}

if (! in_array($options['engine'], ['sqlite', 'mysql', 'pgsql', 'all'], true)) {
    fwrite(STDERR, "Unknown engine: {$options['engine']}\n");
    exit(64);
}

if ($options['db'] !== null) {
    if ($options['engine'] !== 'sqlite') {
        fwrite(STDERR, "--db adds server engines to a SQLite selection; name the engine alone to run the selection there.\n");
        exit(64);
    }

    foreach ($options['db'] === 'auto' ? [] : $options['db'] as $engine) {
        if (! in_array($engine, ['mysql', 'pgsql'], true)) {
            fwrite(STDERR, "--db takes mysql and pgsql, not {$engine}.\n");
            exit(64);
        }
    }
}

/**
 * @return list<string>|null the changed files, or null when git cannot say
 */
function changedFiles(string $root, ?string $base): ?array
{
    // --no-renames: a moved file lists both paths, so the zone it left is selected too.
    $commands = $base === null
        ? ['git diff --no-renames --name-only HEAD', 'git ls-files --others --exclude-standard']
        : ['git diff --no-renames --name-only '.escapeshellarg($base).'...HEAD', 'git diff --no-renames --name-only HEAD', 'git ls-files --others --exclude-standard'];
    $files = [];

    foreach ($commands as $command) {
        $output = [];
        exec('cd '.escapeshellarg($root)." && {$command} 2>/dev/null", $output, $code);

        if ($code !== 0) {
            return null;
        }

        $files = [...$files, ...array_filter($output, fn (string $line): bool => $line !== '')];
    }

    return array_values(array_unique($files));
}

$files = $options['files'] ?? changedFiles($root, $options['base']);

if ($files === null) {
    fwrite(STDERR, "git could not list the changes here: run the full suite (`scripts/t all`).\n");
    exit(2);
}

$map = ZoneMap::load($root);
$selection = $map->select($files);

if ($files === []) {
    fwrite(STDOUT, "No changed files: nothing was selected. This is not a passing run; `scripts/t all` runs the full suite.\n");
    exit(0);
}

if ($selection['harness'] !== []) {
    fwrite(STDERR, "The change touches the test harness or the dependencies:\n  ".implode("\n  ", $selection['harness'])."\nOnly the full suite is a safe answer: run `scripts/t all`.\n");
    exit(2);
}

if ($selection['unmapped'] !== []) {
    fwrite(STDERR, "These files are in no zone, harness or ignore path of tests/zones.json:\n  ".implode("\n  ", $selection['unmapped'])."\nThe map cannot choose tests for them: run `scripts/t all`, then add them to the map.\n");
    exit(2);
}

if ($selection['zones'] === []) {
    fwrite(STDOUT, 'Nothing to run: every changed path is ignored by the zone map ('.implode(', ', array_slice($selection['ignored'], 0, 5)).(count($selection['ignored']) > 5 ? ', ...' : '').").\n");
    exit(0);
}

/**
 * The changed files that can behave differently per engine: migrations, schema and database directories, and PHP that
 * talks to the database directly. A deleted file is judged by its path alone.
 *
 * @param  list<string>  $files
 * @return list<string>
 */
function databaseLayerFiles(string $root, array $files): array
{
    return array_values(array_filter($files, function (string $file) use ($root): bool {
        if (preg_match('#(^|/)(database|migrations|Migrations|Schema)/#', $file) === 1) {
            return true;
        }

        $path = $root.'/'.$file;

        return str_ends_with($file, '.php') && is_file($path)
            && preg_match('/\\bIlluminate\\\\Database\\\\|\\b(DB|Schema)::/', (string) file_get_contents($path)) === 1;
    }));
}

if ($options['db'] === 'auto') {
    $databaseFiles = databaseLayerFiles($root, $files);

    if ($databaseFiles === []) {
        fwrite(STDOUT, "--db=auto: no changed file touches the database layer; the server engines are not needed for this change.\n");
        $options['db'] = null;
    } else {
        fwrite(STDOUT, "--db=auto: the database layer changed, adding pgsql:\n  ".implode("\n  ", array_slice($databaseFiles, 0, 10)).(count($databaseFiles) > 10 ? "\n  ..." : '')."\n");
        $options['db'] = ['pgsql'];
    }
}

$standalone = [];
$zones = [];

foreach ($selection['zones'] as $name) {
    $zone = $map->zones[$name];

    if (($zone['standalone'] ?? null) !== null) {
        $standalone[$name] = $zone['standalone'];

        continue;
    }

    if ($options['quick'] && ($zone['tail'] ?? false)) {
        continue;
    }

    $zones[] = $name;
}

/**
 * The root groups of the zones that own tests of the root suite, the packages whose own suite a zone owns, and the
 * module test directories inside packages/core, which run as paths of the root suite (root vendor, root autoload-dev).
 */
$rootZones = [];
$packages = [];
$modules = [];

foreach ($zones as $name) {
    foreach ($map->zones[$name]['tests'] as $path) {
        if (str_starts_with($path, 'tests/')) {
            $rootZones[$name] = true;
        } elseif (preg_match('#^packages/core/modules/[a-z-]+/tests$#', $path) === 1) {
            $modules[$name][] = $path;
        } elseif (preg_match('#^packages/([a-z-]+)/tests$#', $path, $match) === 1) {
            $packages[$name] = $match[1];
        }
    }
}
$modulePaths = array_values(array_unique(array_merge([], ...array_values($modules))));

fwrite(STDOUT, 'Changed files: '.count($files)."\n");

foreach ($selection['zones'] as $name) {
    fwrite(STDOUT, sprintf("  %-12s %s%s\n", $name, $selection['reasons'][$name] ?? '', isset($standalone[$name]) ? ' (standalone)' : (! in_array($name, $zones, true) ? ' (skipped by --quick)' : '')));
}

$script = $root.'/scripts/t';
$base = [$script];
$forward = [];

if ($options['jobs'] !== null) {
    $forward[] = '-j'.$options['jobs'];
}

if ($options['keep']) {
    $forward[] = '--keep';
}

/**
 * @param  list<string>  $groupNames  group names of the root suite
 * @param  array<string, string>  $packageSuites  zone => package whose own suite runs
 * @return list<list<string>> the scripts/t invocations (module test directories run as root-suite paths)
 */
$commandsFor = function (string $engine, array $groupNames, array $packageSuites) use ($base, $forward, $passthrough, $modulePaths): array {
    $commands = [];

    if ($groupNames !== []) {
        $commands[] = [...$base, $engine, ...$forward, ...array_map(fn (string $group): string => '--group='.$group, $groupNames), ...$passthrough];
    }

    foreach (array_unique(array_values($packageSuites)) as $package) {
        $commands[] = [...$base, $engine, ...$forward, '-p', $package, ...$passthrough];
    }

    foreach ($modulePaths as $path) {
        $commands[] = [...$base, $engine, ...$forward, $path, ...$passthrough];
    }

    return $commands;
};

$plans = [[$options['engine'], $commandsFor($options['engine'], array_map(fn (string $name): string => "zone:{$name}", array_keys($rootZones)), $packages)]];

if ($options['db'] !== null) {
    // The engine-dependent slice of the selected zones, on each server engine: the root groups `database:<zone>` and the
    // package suites (all of which boot the database).
    $slice = array_values(array_filter(array_keys($rootZones), fn (string $name): bool => array_any($map->database, fn (string $path): bool => array_any($map->zones[$name]['tests'], fn (string $test): bool => ZoneMap::covers($path, $test) || ZoneMap::covers($test, $path)))));

    foreach ($options['db'] as $engine) {
        $plans[] = [$engine, $commandsFor($engine, array_map(fn (string $name): string => "database:{$name}", $slice), $packages)];
    }
}

foreach ($standalone as $name => $command) {
    fwrite(STDOUT, "\nZone {$name} is not part of the default Pest run; run it separately: {$command}\n");
}

if (array_sum(array_map(fn (array $plan): int => count($plan[1]), $plans)) === 0) {
    fwrite(STDERR, "\nThe selection holds no runnable zone (--quick skipped the tail zones). Run without --quick or run `scripts/t all`.\n");
    exit(2);
}

$status = 0;

foreach ($plans as [$engine, $commands]) {
    foreach ($commands as $command) {
        $line = implode(' ', ['scripts/t', ...array_map(fn (string $part): string => preg_match('/^[A-Za-z0-9_.=:,\/-]+$/', $part) === 1 ? $part : escapeshellarg($part), array_slice($command, 1))]);
        fwrite(STDOUT, "\n[{$engine}] {$line}\n");

        if ($options['dry-run']) {
            continue;
        }

        passthru('cd '.escapeshellarg($root).' && '.implode(' ', array_map('escapeshellarg', $command)), $code);
        $status = $status === 0 ? $code : $status;
    }
}

exit($status);
