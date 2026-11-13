#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Paths for a PostgreSQL or MySQL Pest run.
 *
 * SQLite already runs the whole root suite. A server run repeats only the tests that boot the
 * job connection: Feature, Integration, Performance, Golden, the module trees, and Arch or
 * Consumer files whose case migrates that connection. Static Arch and Unit do not. A file-level
 * database-free group does not. OwnershipGateTest forces its own SQLite connection, so the
 * server engine would not see it.
 *
 * One path per line. The workflow passes the lines to Pest.
 */
$root = dirname(__DIR__);
$paths = [
    'tests/Feature',
    'tests/Integration',
    'tests/Performance',
    'tests/Golden',
    'packages/forum/tests',
    'packages/voice-message/tests',
];

$files = [];
foreach (['tests/Arch', 'tests/Consumers'] as $directory) {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory, FilesystemIterator::SKIP_DOTS));

    foreach ($iterator as $file) {
        if (! $file->isFile() || ! str_ends_with($file->getFilename(), 'Test.php')) {
            continue;
        }

        if (str_contains($file->getPathname(), '/Fixtures/') || str_contains($file->getPathname(), '/Support/')) {
            continue;
        }

        $source = (string) file_get_contents($file->getPathname());

        $bootsJobConnection = preg_match('/^uses\((?:TestCase|[A-Za-z0-9_\\\\]+TestCase)::class\);/m', $source) === 1
            && preg_match('/^uses\(OwnershipTestCase::class\);/m', $source) !== 1
            && preg_match('/^pest\(\)->group\(\'database-free\'\);/m', $source) !== 1;

        if (! $bootsJobConnection) {
            continue;
        }

        $files[] = substr($file->getPathname(), strlen($root) + 1);
    }
}

sort($files);

foreach ([...$paths, ...$files] as $path) {
    echo $path, PHP_EOL;
}
