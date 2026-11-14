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
 * By default, print one path per line for inspection. With --configuration, print a
 * PHPUnit configuration for the same selection: ParaTest accepts only one positional path.
 */
$root = dirname(__DIR__);
$arguments = array_slice($argv, 1);

if ($arguments !== [] && $arguments !== ['--configuration']) {
    fwrite(STDERR, "Usage: php scripts/ci-server-suite.php [--configuration]\n");
    exit(2);
}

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

if ($arguments === ['--configuration']) {
    $document = new DOMDocument;
    $document->preserveWhiteSpace = false;
    $document->formatOutput = true;
    $document->load($root.'/phpunit.xml', LIBXML_NONET);
    $configuration = $document->documentElement;
    $previous = $document->getElementsByTagName('testsuites')->item(0);

    if (! $configuration instanceof DOMElement || ! $previous instanceof DOMElement) {
        throw new RuntimeException('The root PHPUnit configuration must declare its test suites.');
    }

    $suites = $document->createElement('testsuites');
    $suite = $document->createElement('testsuite');
    $suite->setAttribute('name', 'Server');
    $suites->appendChild($suite);

    foreach ($listed as $path) {
        $entry = $document->createElement(is_dir($root.'/'.$path) ? 'directory' : 'file');
        $entry->appendChild($document->createTextNode($root.'/'.$path));
        $suite->appendChild($entry);
    }
    $configuration->replaceChild($suites, $previous);

    // CI keeps the generated XML with its JUnit report. Preserve the root config's
    // bootstrap and source paths when PHPUnit resolves them from that other directory.
    $bootstrap = $configuration->getAttribute('bootstrap');
    $configuration->setAttribute('bootstrap', str_starts_with($bootstrap, '/') ? $bootstrap : $root.'/'.$bootstrap);
    $schema = $configuration->getAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'noNamespaceSchemaLocation');
    $configuration->setAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'xsi:noNamespaceSchemaLocation', str_starts_with($schema, '/') ? $schema : $root.'/'.$schema);

    foreach ((new DOMXPath($document))->query('//directory | //file') as $entry) {
        $path = trim($entry->textContent);

        if (! str_starts_with($path, '/')) {
            $entry->textContent = $root.'/'.$path;
        }
    }

    echo $document->saveXML();
    exit(0);
}

foreach ($listed as $path) {
    echo $path, PHP_EOL;
}
