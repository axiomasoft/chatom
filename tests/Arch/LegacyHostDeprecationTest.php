<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

it('allows exact host adapters and refuses legacy interfaces in ordinary first-party code', function (bool $publicProfile): void {
    $root = dirname(__DIR__, 2);
    $process = new Process([
        PHP_BINARY, 'vendor/bin/phpstan', 'analyse', '--no-progress', '--error-format=json', '--memory-limit=1G',
        ...($publicProfile ? ['--configuration=phpstan.public.neon.php'] : []),
        'packages/core/src/Documents/NodeDefinition.php',
        'packages/core/src/Documents/Internal/Compatibility/LegacyHostExtensionAdapter.php',
        'packages/core/src/Agents/Internal/Services/MessageAgentReply.php',
        'packages/core/src/Audit/Internal/DatabaseAuditRecorder.php',
        'packages/core/src/Audit/Internal/Services/RecordingAuditRecorder.php',
        'packages/core/src/Audit/Internal/LegacyHostAuditAdapter.php',
        'packages/testkit/src/Internal/Compatibility/LegacyAgentHandler.php',
        'tests/Arch/fixtures/deprecations/ForbiddenLegacyCall.php',
        'tests/Arch/fixtures/deprecations/ForbiddenLegacyAudit.php',
        'tests/Arch/fixtures/deprecations/ForbiddenLegacyAgent.php',
    ], $root, ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:']);
    $process->setTimeout(120);
    $process->run();
    $report = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

    expect($process->getExitCode())->toBe(1)
        ->and($report['totals']['file_errors'])->toBe(3)
        ->and(array_keys($report['files']))->toEqualCanonicalizing([
            $root.'/tests/Arch/fixtures/deprecations/ForbiddenLegacyCall.php',
            $root.'/tests/Arch/fixtures/deprecations/ForbiddenLegacyAudit.php',
            $root.'/tests/Arch/fixtures/deprecations/ForbiddenLegacyAgent.php',
        ])
        ->and($report['files'][$root.'/tests/Arch/fixtures/deprecations/ForbiddenLegacyCall.php']['messages'][0]['identifier'])->toBe('parameter.deprecatedInterface');
})->with(['whole source profile' => [false], 'public profile' => [true]]);
