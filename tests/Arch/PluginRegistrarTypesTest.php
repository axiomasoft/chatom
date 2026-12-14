<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

it('refuses closures in plugin registrations at analysis time', function (): void {
    $root = dirname(__DIR__, 2);
    $process = new Process([PHP_BINARY, 'vendor/bin/phpstan', 'analyse', '-c', 'tests/Arch/fixtures/plugins/phpstan.neon', '--error-format=json', '--no-progress', '--memory-limit=1G'], $root);
    $process->run();
    // The JSON report is one line; PHP startup warnings or trailing hints may surround it.
    $output = $process->getOutput();
    $report = null;
    foreach (preg_split('/\R/', $output) ?: [] as $line) {
        $start = strpos($line, '{"totals"');

        if ($start !== false) {
            $end = strrpos($line, '}');
            $report = json_decode(substr($line, $start, $end === false ? null : $end - $start + 1), true, flags: JSON_THROW_ON_ERROR);
        }
    }
    expect($report)->toBeArray('phpstan did not print a JSON report: '.$output.$process->getErrorOutput());
    $files = [];
    foreach ($report['files'] as $file => $result) {
        $files[basename($file)] = array_map(static fn (array $message): string => $message['identifier'].' '.$message['message'], $result['messages']);
    }

    expect(array_keys($files))->toBe(['ClosureRegistrar.php'])
        ->and($files['ClosureRegistrar.php'])->toBe([
            'argument.type Parameter #1 $stage of method Chatom\Plugins\PluginRegistrar::stage() expects Chatom\Operations\Pipeline\StageDefinition, Closure given.',
            'argument.type Parameter #1 $group of method Chatom\Plugins\PluginRegistrar::routeGroup() expects Chatom\Http\RouteContribution, Closure given.',
        ]);
});
