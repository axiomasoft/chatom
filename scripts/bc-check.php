#!/usr/bin/env php
<?php

declare(strict_types=1);

use ChatomTooling\Quality\BcSnapshots;

$root = dirname(__DIR__);
require $root.'/vendor/autoload.php';
require_once __DIR__.'/quality/BcSnapshots.php';

try {
    $options = getopt('', ['mode:', 'package:', 'from:', 'to:', 'output:']);
    $mode = $options['mode'] ?? 'prepare';

    if (! in_array($mode, ['prepare', 'enforce', 'self-test'], true)) {
        throw new RuntimeException('Mode must be prepare, enforce or self-test');
    }

    if ($mode === 'enforce' && ! isset($options['from'])) {
        throw new RuntimeException('Enforce requires --from=<explicit release tag>');
    }
    $output = $options['output'] ?? $root.'/var/bc-check/'.$mode.'-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(3));
    $snapshots = new BcSnapshots($root);
    $report = $mode === 'self-test'
        ? $snapshots->selfTest($output)
        : $snapshots->run($mode, $options['package'] ?? 'all', $options['from'] ?? 'HEAD^', $options['to'] ?? 'HEAD', $output);
    echo json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;

    if ($mode === 'enforce') {
        foreach ($report['packages'] as $package) {
            if (($package['comparison']['exit'] ?? 0) === 3) {
                exit(3);
            }
        }
    }
    exit(0);
} catch (Throwable $error) {
    fwrite(STDERR, 'BC_CHECK_ERROR: '.$error->getMessage().PHP_EOL);
    exit(1);
}
