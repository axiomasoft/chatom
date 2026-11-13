<?php

declare(strict_types=1);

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
        'tests/Feature',
        'tests/Integration',
        'tests/Performance',
        'tests/Golden',
        'packages/forum/tests',
        'packages/voice-message/tests',
        'tests/Arch/SchemaJsonColumnsTest.php',
        'tests/Arch/ProjectionRecoveryCoverageTest.php',
        'tests/Arch/FrozenIdentitiesTest.php',
        'tests/Consumers/Tenancy/TenancyRecipesTest.php',
    )->and($paths)->not->toContain(
        'tests/Unit',
        'tests/Arch',
        'tests/Consumers',
        'tests/Arch/PackageGraphTest.php',
        'tests/Arch/OwnershipGateTest.php',
        'tests/Arch/AfterCommitStagesTest.php',
        'tests/Arch/RequiredEffectsCatalogueTest.php',
        'tests/Consumers/Docs/DataModelDocumentTest.php',
    );

    foreach ($paths as $path) {
        expect($path)->not->toStartWith('tests/Unit/');
    }
});
