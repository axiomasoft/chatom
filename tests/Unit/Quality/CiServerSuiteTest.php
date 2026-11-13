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
