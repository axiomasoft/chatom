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
    $options = getopt('', ['config-check', 'self-test', 'coverage-only', 'check-reports', 'plan', 'package:', 'zone:', 'mode:', 'base:', 'threads:', 'output:', 'help']);

    if (isset($options['help'])) {
        echo "mutation.php [--config-check|--self-test|--plan|--coverage-only|--check-reports]\n  --package=all|NAME --zone=all|security|consistency|general --mode=full|pr --base=COMMIT\n  --threads=N (default: CPU count, at most 8) --output=var/mutation\n";
        exit(0);
    }
    $root = dirname(__DIR__);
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
