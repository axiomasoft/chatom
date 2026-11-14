#!/usr/bin/env php
<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';
require_once __DIR__.'/quality/MutationPlan.php';
require_once __DIR__.'/quality/MutationCoverage.php';

use ChatomTooling\Quality\MutationCoverage;
use ChatomTooling\Quality\MutationPlan;

const MINIMUM_LINE_COVERAGE = 90.0;

try {
    $root = dirname(__DIR__);
    $directory = $root.'/var/coverage';
    $coverage = new MutationCoverage($root);
    $coverage->directory($directory.'/root');
    $config = $coverage->rootConfig($root.'/phpunit.xml', $directory.'/root');
    $coverage->runSuite($config, $root.'/tests', $directory.'/root', workers: 4);
    $parts = [$directory.'/root'];
    $sources = [];

    foreach (array_keys(new MutationPlan($root)->packages()) as $package) {
        $source = $root.'/packages/'.$package.'/src';

        if (! is_dir($source)) {
            continue;
        }

        $sources[] = $source;
        $tests = $root.'/packages/'.$package.'/tests';

        if (! is_dir($tests)) {
            throw new RuntimeException('Source package has no tests: '.$package);
        }

        $part = $directory.'/'.$package;
        $config = $coverage->config($part, [$tests], [$source]);
        $coverage->runSuite($config, $tests, $part);
        $parts[] = $part;
        echo 'Covered owning suite: '.$package.PHP_EOL;
    }

    $coverage->merge($parts, $directory, $sources, new MutationPlan($root)->fingerprint('line-coverage'));
    $document = new DOMDocument;

    if (! $document->load($directory.'/clover.xml', LIBXML_NONET)) {
        throw new RuntimeException('Cannot read merged Clover report');
    }

    $metrics = new DOMXPath($document)->query('/coverage/project/metrics')?->item(0);

    if (! $metrics instanceof DOMElement) {
        throw new RuntimeException('Missing merged coverage totals');
    }

    $total = (int) $metrics->getAttribute('statements');
    $covered = (int) $metrics->getAttribute('coveredstatements');

    if ($total <= 0 || $covered < 0 || $covered > $total) {
        throw new RuntimeException('Invalid merged coverage denominator');
    }

    $percent = 100.0 * $covered / $total;
    printf("Merged line coverage: %d/%d = %.3f%%; required %.1f%%\n", $covered, $total, $percent, MINIMUM_LINE_COVERAGE);

    if ($percent < MINIMUM_LINE_COVERAGE) {
        throw new RuntimeException('Merged line coverage is below the unchanged 90% floor');
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
}
