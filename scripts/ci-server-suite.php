#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Paths for a PostgreSQL or MySQL Pest run.
 *
 * SQLite already runs the whole root suite. A server run repeats only the tests that boot the
 * job connection: Feature, Integration, Performance, Golden, the module trees, and Arch or
 * Consumer files whose case migrates that connection. Static Arch and Unit do not. A file-level
 * database-free group does not, except where the file still writes or the group is conditional.
 * OwnershipGateTest forces its own SQLite connection, so the server engine would not see it.
 *
 * One path per line. The workflow passes the lines to Pest.
 */
$root = dirname(__DIR__);

/**
 * SQLite already runs these. They do not use the job connection. EchoBotScenarioTest carries
 * the same group and still writes, so it stays. Engine-conditional groups stay too.
 *
 * @var list<string>
 */
$omit = [
    'tests/Integration/Security/EgressFuzzTest.php',
    'tests/Integration/Security/DocumentLimitsFuzzTest.php',
    'tests/Integration/Schema/BaselineDdlTest.php',
    'tests/Golden/NormalizerTest.php',
    'tests/Performance/QueryPlan/QueryIndexParityTest.php',
    'tests/Integration/GoldenRenameMapTest.php',
    'tests/Integration/Plugins/GraphDeterminismTest.php',
    'tests/Feature/Agents/AgentGraphTest.php',
    'tests/Feature/Api/ActorRefTypesTest.php',
    'tests/Feature/Documents/ExtensionActionRequestTest.php',
    'tests/Feature/Testkit/StoredValueTest.php',
];

$paths = [
    'packages/forum/tests',
    'packages/voice-message/tests',
];

foreach (['tests/Feature', 'tests/Integration', 'tests/Performance', 'tests/Golden'] as $directory) {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory, FilesystemIterator::SKIP_DOTS));

    foreach ($iterator as $file) {
        if (! $file->isFile() || ! str_ends_with($file->getFilename(), 'Test.php')) {
            continue;
        }

        $relative = substr($file->getPathname(), strlen($root) + 1);

        if (in_array($relative, $omit, true)) {
            continue;
        }

        $paths[] = $relative;
    }
}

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

$listed = [...$paths, ...$files];
sort($listed);

foreach ($listed as $path) {
    echo $path, PHP_EOL;
}
