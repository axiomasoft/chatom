<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

it('types Eloquent instance forwarding without disabling strict call checks', function (): void {
    $root = dirname(__DIR__, 3);
    $positive = new Process([
        PHP_BINARY, 'vendor/bin/phpstan', 'analyse', '-c', 'phpstan.strict.neon',
        '--no-progress', '--memory-limit=1G', '--error-format=json',
        'tests/Unit/Quality/fixtures/larastan-instance-positive.php',
    ], $root, timeout: 120);
    $positive->run();
    expect($positive->getExitCode())->toBe(0, $positive->getOutput().$positive->getErrorOutput());

    $negative = new Process([
        PHP_BINARY, 'vendor/bin/phpstan', 'analyse', '-c', 'phpstan.strict.neon',
        '--no-progress', '--memory-limit=1G', '--error-format=json',
        'tests/Unit/Quality/fixtures/larastan-instance-negative.php',
    ], $root, timeout: 120);
    $negative->run();
    expect($negative->getExitCode())->toBe(1);
    $output = $negative->getOutput();

    if (str_starts_with(trim($output), 'Warning: PHP Startup:')) {
        $jsonStart = strpos($output, '{');

        if ($jsonStart !== false) {
            $output = substr($output, $jsonStart);
        }
    }

    $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    $messages = array_merge(...array_column($report['files'], 'messages'));
    expect(array_column($messages, 'identifier'))->toEqualCanonicalizing([
        'staticMethod.dynamicCall', 'argument.type', 'method.notFound', 'return.type',
    ]);
});
