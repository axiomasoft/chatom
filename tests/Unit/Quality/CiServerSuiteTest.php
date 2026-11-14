<?php

declare(strict_types=1);

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/** @return list<string> */
function ciServerSuitePaths(): array
{
    $process = new Process([PHP_BINARY, dirname(__DIR__, 3).'/scripts/ci-server-suite.php']);
    $process->mustRun();

    return array_values(array_filter(explode("\n", $process->getOutput()), static fn (string $line): bool => $line !== ''));
}

it('keeps the server suite on the tests that boot the job connection', function (): void {
    $paths = ciServerSuitePaths();

    expect($paths)->toContain(
        'tests/Feature/Agents/EchoBotScenarioTest.php',
        'tests/Golden/RestGoldenTest.php',
        'packages/forum/tests',
        'packages/voice-message/tests',
        'tests/Arch/SchemaJsonColumnsTest.php',
        'tests/Arch/ProjectionRecoveryCoverageTest.php',
        'tests/Arch/FrozenIdentitiesTest.php',
        'tests/Consumers/Tenancy/TenancyRecipesTest.php',
    )->and($paths)->not->toContain(
        'tests/Feature',
        'tests/Integration',
        'tests/Performance',
        'tests/Golden',
        'tests/Unit',
        'tests/Arch',
        'tests/Consumers',
        'tests/Arch/PackageGraphTest.php',
        'tests/Arch/OwnershipGateTest.php',
        'tests/Arch/AfterCommitStagesTest.php',
        'tests/Arch/RequiredEffectsCatalogueTest.php',
        'tests/Consumers/Docs/DataModelDocumentTest.php',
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
    );

    foreach ($paths as $path) {
        expect($path)->not->toStartWith('tests/Unit/');
    }
});

it('exports the same selection with the root PHPUnit safety settings and absolute paths', function (): void {
    $root = dirname(__DIR__, 3);
    $process = new Process([PHP_BINARY, $root.'/scripts/ci-server-suite.php', '--configuration']);
    $process->mustRun();
    $document = new DOMDocument;
    $document->loadXML($process->getOutput(), LIBXML_NONET);
    $xpath = new DOMXPath($document);
    $paths = [];

    foreach ($xpath->query('/phpunit/testsuites/testsuite/*') as $entry) {
        $paths[] = substr($entry->textContent, strlen($root) + 1);
    }

    expect($paths)->toBe(ciServerSuitePaths())
        ->and($xpath->evaluate('string(/phpunit/testsuites/testsuite/@name)'))->toBe('Server')
        ->and($xpath->evaluate('string(/phpunit/@bootstrap)'))->toBe($root.'/vendor/autoload.php')
        ->and($xpath->evaluate('string(/phpunit/@failOnEmptyTestSuite)'))->toBe('true')
        ->and($xpath->evaluate('string(/phpunit/@failOnWarning)'))->toBe('true')
        ->and($xpath->evaluate('string(/phpunit/php/env[@name="APP_ENV"]/@value)'))->toBe('testing')
        ->and($xpath->evaluate('string(/phpunit/php/env[@name="CHATOM_TEST_DESTRUCTIVE_OPT_IN"]/@value)'))->toBe('1');

    foreach ($xpath->query('/phpunit/source/include/directory') as $entry) {
        expect($entry->textContent)->toStartWith($root.'/packages/');
    }
});

it('runs the generated selection through the real parallel runner without loading excluded tests', function (): void {
    $root = dirname(__DIR__, 3);
    $directory = sys_get_temp_dir().'/chatom-server-suite-'.bin2hex(random_bytes(6));
    $filesystem = new Filesystem;
    $filesystem->mkdir(array_map(static fn (string $path): string => $directory.'/'.$path, [
        'scripts', 'src', 'var/ci', 'packages/forum/tests', 'packages/voice-message/tests',
        'tests/Feature', 'tests/Integration', 'tests/Performance', 'tests/Golden', 'tests/Arch', 'tests/Consumers', 'tests/Unit',
    ]), 0700);

    try {
        $filesystem->copy($root.'/scripts/ci-server-suite.php', $directory.'/scripts/ci-server-suite.php');
        $filesystem->symlink($root.'/vendor', $directory.'/vendor');
        file_put_contents($directory.'/phpunit.xml', <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
         xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
         bootstrap="vendor/autoload.php" failOnEmptyTestSuite="true" failOnWarning="true">
    <testsuites><testsuite name="Unselected"><directory>tests/Unit</directory></testsuite></testsuites>
    <source><include><directory>src</directory></include></source>
    <php><env name="CHATOM_SERVER_SUITE_PROBE" value="selected" force="true"/></php>
</phpunit>
XML);
        foreach ([
            'tests/Feature/ServerFeatureProbeTest.php' => 'ServerFeatureProbeTest',
            'packages/forum/tests/ServerForumProbeTest.php' => 'ServerForumProbeTest',
            'packages/voice-message/tests/ServerVoiceProbeTest.php' => 'ServerVoiceProbeTest',
        ] as $path => $class) {
            file_put_contents($directory.'/'.$path, '<?php final class '.$class.' extends \\PHPUnit\\Framework\\TestCase { public function testGeneratedServerSelection(): void { self::assertSame("selected", getenv("CHATOM_SERVER_SUITE_PROBE")); } }');
        }
        file_put_contents($directory.'/tests/Unit/ExcludedProbeTest.php', '<?php throw new \\RuntimeException("Unselected unit test was loaded.");');

        $configuration = new Process([PHP_BINARY, $directory.'/scripts/ci-server-suite.php', '--configuration']);
        $configuration->mustRun();
        file_put_contents($directory.'/var/ci/server-phpunit.xml', $configuration->getOutput());

        $process = new Process([
            PHP_BINARY, $root.'/vendor/bin/pest',
            '--configuration='.$directory.'/var/ci/server-phpunit.xml', '--testsuite=Server',
            '--test-directory='.$filesystem->makePathRelative($directory.'/tests', $root),
            '--parallel', '--processes=2', '--colors=never', '--log-junit='.$directory.'/var/ci/junit.xml',
        ], $directory, [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:',
            'PARATEST' => false, 'PEST_PARALLEL' => false, 'TEST_TOKEN' => false, 'UNIQUE_TEST_TOKEN' => false,
        ]);
        $process->setTimeout(60);
        $process->run();

        expect($process->isSuccessful())->toBeTrue($process->getOutput().$process->getErrorOutput());
        $report = new DOMDocument;
        $report->load($directory.'/var/ci/junit.xml', LIBXML_NONET);
        $cases = (new DOMXPath($report))->query('//testcase');

        expect($cases)->toHaveCount(3);
        $classes = [];
        foreach ($cases as $case) {
            $classes[] = $case->getAttribute('classname');
        }
        sort($classes);
        expect($classes)->toBe(['ServerFeatureProbeTest', 'ServerForumProbeTest', 'ServerVoiceProbeTest']);
    } finally {
        $filesystem->remove($directory);
    }
});
