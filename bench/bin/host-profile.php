<?php

declare(strict_types=1);

/**
 * Machine-local host profile helper:
 *   php bench/bin/host-profile.php init <file> <id> [label]
 *   php bench/bin/host-profile.php check|id <file>
 *   php bench/bin/host-profile.php baseline-dir <file> <ci|ref>
 */
require __DIR__.'/../../vendor/autoload.php';

use Chatom\Bench\Results\Environment;
use Chatom\Bench\Results\HostProfile;

$command = $argv[1] ?? '';
$path = $argv[2] ?? '';

if ($path === '') {
    fwrite(STDERR, "usage: host-profile.php init|check|id|baseline-dir <file> [id|tier] [label]\n");
    exit(2);
}

if ($command === 'init') {
    $id = $argv[3] ?? '';
    $label = $argv[4] ?? $id;

    if ($id === '') {
        fwrite(STDERR, "usage: host-profile.php init <file> <id> [label]\n");
        exit(2);
    }

    if (is_file($path)) {
        fwrite(STDERR, "Host profile [{$path}] already exists.\n");
        exit(1);
    }

    $profile = HostProfile::current($id, $label);
    $profile->write($path);
    echo "wrote {$path} for [{$profile->id()}]\n";

    exit(0);
}

$profile = HostProfile::read($path);

if ($command === 'check') {
    $violations = $profile->resultViolations(['environment' => ['host' => Environment::host()]]);

    if ($violations !== []) {
        fwrite(STDERR, implode("\n", $violations)."\n");
        exit(1);
    }

    echo "OK: {$path} [{$profile->id()}]\n";

    exit(0);
}

if ($command === 'id') {
    echo $profile->id()."\n";

    exit(0);
}

if ($command === 'baseline-dir') {
    echo $profile->baselineDirectory(dirname(__DIR__), $argv[3] ?? '')."\n";

    exit(0);
}

fwrite(STDERR, "unknown command [{$command}]\n");
exit(2);
