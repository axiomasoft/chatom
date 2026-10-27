<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

it('allows exact host adapters and refuses legacy interfaces in ordinary first-party code', function (): void {
    $root = dirname(__DIR__, 2);
    $process = new Process([
        PHP_BINARY, 'vendor/bin/phpstan', 'analyse', '--no-progress', '--error-format=json', '--memory-limit=1G',
        'packages/core/src/Documents/Internal/Compatibility/LegacyHostExtensionAdapter.php',
        'tests/Arch/fixtures/deprecations/ForbiddenLegacyCall.php',
    ], $root, ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:']);
    $process->setTimeout(120);
    $process->run();
    $report = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

    expect($process->getExitCode())->toBe(1)
        ->and($report['totals']['file_errors'])->toBe(1)
        ->and(array_keys($report['files']))->toBe([$root.'/tests/Arch/fixtures/deprecations/ForbiddenLegacyCall.php'])
        ->and($report['files'][$root.'/tests/Arch/fixtures/deprecations/ForbiddenLegacyCall.php']['messages'][0]['identifier'])->toBe('parameter.deprecatedInterface');
});
