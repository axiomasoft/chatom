#!/usr/bin/env php
<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';
foreach (['MutationPlan', 'MutationReport', 'MutationCoverage', 'MutationRunner', 'MutationSelfTest'] as $class) {
    require_once __DIR__.'/quality/'.$class.'.php';
}

use ChatomTooling\Quality\MutationPlan;
use ChatomTooling\Quality\MutationRunner;
use ChatomTooling\Quality\MutationSelfTest;

try {
    $options = getopt('', ['config-check', 'self-test', 'coverage-only', 'check-reports', 'plan', 'refresh-inventory', 'package:', 'zone:', 'mode:', 'base:', 'threads:', 'output:', 'help']);

    if (isset($options['help'])) {
        echo "mutation.php [--config-check|--self-test|--plan|--coverage-only|--check-reports|--refresh-inventory]\n  --package=all|NAME --zone=all|security|consistency|general --mode=full|pr --base=COMMIT\n  --threads=N (default: CPU count, at most 8) --output=var/mutation\n";
        exit(0);
    }
    $root = dirname(__DIR__);

    if (isset($options['refresh-inventory'])) {
        echo json_encode(mutationRefreshInventory($root), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        exit(0);
    }
    $output = $options['output'] ?? $root.'/var/mutation';

    if (! str_starts_with($output, '/')) {
        $output = $root.'/'.$output;
    }
    $runner = new MutationRunner($root, $output);
    $result = $runner->configCheck();

    if (isset($options['self-test'])) {
        $result = MutationSelfTest::run($root, $output);
    } elseif (! isset($options['config-check'])) {
        $plan = new MutationPlan($root);
        $scopes = $plan->plan($options['package'] ?? 'all', $options['zone'] ?? 'all', $options['mode'] ?? 'full', $options['base'] ?? null);

        if (isset($options['plan'])) {
            $result = ['include' => $scopes, 'reason' => $scopes === [] ? 'No executable AM source/test/harness changes; full metapackage N/A' : 'Selected owning package/zone scopes'];
        } elseif (isset($options['coverage-only'])) {
            $result = [];
            foreach (array_unique(array_column($scopes, 'package')) as $package) {
                $result[$package] = $runner->coverage($package);
            }
        } else {
            // Infection runs one mutant per thread; the owning configs keep the baseline of 2 and the CLI scales it to the host.
            $threads = filter_var($options['threads'] ?? (string) MutationRunner::defaultThreads(), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

            if ($threads === false) {
                throw new RuntimeException('Threads must be a positive integer');
            }
            $result = [];
            foreach ($scopes as $scope) {
                $result[] = ['package' => $scope['package'], 'zone' => $scope['zone'], 'result' => isset($options['check-reports']) ? $runner->check($scope) : $runner->run($scope, $threads)];
            }

            if ($scopes === []) {
                $result = ['scopes' => [], 'reason' => 'No selected files: verified package/zone inventory or empty PR diff; full metapackage has no source'];
            }
        }
    }
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage()."\n");
    exit(1);
}

/**
 * Rewrite tests/Arch/mutation-zones.json `files` from the ownership catalogue: one row per PHP file of every mutation
 * unit's src, by unit then path. Existing rows are kept as they are (a declaration exception keeps its recorded hash, so a
 * changed declarative file still fails the inventory until someone reviews it); a new file gets its computed zone and
 * unit; a row of a removed file is dropped.
 *
 * @return array{added: list<string>, removed: list<string>, files: int}
 */
function mutationRefreshInventory(string $root): array
{
    $plan = new MutationPlan($root);
    $path = $root.'/tests/Arch/mutation-zones.json';
    $map = MutationPlan::json($path);
    $units = [];

    foreach (array_keys($plan->packages()) as $unit) {
        $units[$unit] = $plan->unitDirectory($unit);
    }
    uasort($units, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
    $existing = [];

    foreach ($map['files'] as $row) {
        $existing[$row['path']] = $row;
    }
    $rows = [];

    foreach ($units as $unit => $directory) {
        foreach (MutationPlan::phpFiles($root.'/'.$directory.'/src') as $file) {
            $relative = substr($file, strlen($root) + 1);
            $owner = null;

            foreach ($units as $candidate => $candidateDirectory) {
                if (str_starts_with($relative, $candidateDirectory.'/')) {
                    $owner = $candidate;

                    break;
                }
            }

            if ($owner === $unit) {
                $rows[$relative] = $existing[$relative] ?? ['path' => $relative, 'package' => $unit, 'zone' => MutationPlan::zone($relative, $map['security_files'] ?? [])];
            }
        }
    }
    uasort($rows, static fn (array $a, array $b): int => [$a['package'], $a['path']] <=> [$b['package'], $b['path']]);
    $map['files'] = array_values($rows);
    file_put_contents($path, json_encode($map, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");

    return [
        'added' => array_values(array_diff(array_keys($rows), array_keys($existing))),
        'removed' => array_values(array_diff(array_keys($existing), array_keys($rows))),
        'files' => count($rows),
    ];
}
