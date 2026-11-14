#!/usr/bin/env php
<?php

declare(strict_types=1);

require dirname(__DIR__, 2).'/vendor/autoload.php';

use PHPUnit\Runner\Version;
use Symfony\Component\Process\Process;

if (in_array('--version', $argv, true)) {
    echo 'PHPUnit '.Version::id()." (Pest bridge)\n";
    exit(0);
}

$args = array_slice($argv, 1);
// Infection rewrites test suites, while Pest still needs the owning suite's bootstrap root.
$testDirectory = getenv('CHATOM_MUTATION_TEST_DIRECTORY');
$workingDirectory = dirname(__DIR__, 2);

if (is_string($testDirectory) && $testDirectory !== '') {
    if (str_starts_with($testDirectory, $workingDirectory.'/packages/')) {
        $workingDirectory = dirname($testDirectory);
    }
    $args[] = '--test-directory=tests';
}
// Only the parallel coverage coordinator needs more memory than the normal Infection bridge.
$parallelCoverage = in_array('--chatom-parallel-coverage', $args, true);
$args = array_values(array_filter($args, static fn (string $arg): bool => $arg !== '--chatom-parallel-coverage'));
$memory = $parallelCoverage ? '6G' : '2G';
$command = [PHP_BINARY, '-d', 'memory_limit='.$memory, '-d', 'pcov.enabled='.ini_get('pcov.enabled'), '-d', 'pcov.directory='.ini_get('pcov.directory'), '-d', 'auto_prepend_file='.__DIR__.'/mutation-autoload.php'];
// Preserve Infection's source interceptor when launching the actual test process.
$prepend = ini_get('auto_prepend_file');

$process = new Process([...$command, $workingDirectory.'/vendor/bin/pest', ...$args], cwd: $workingDirectory, env: ['CHATOM_MUTATION_ORIGINAL_PREPEND' => is_string($prepend) ? $prepend : ''], timeout: null);
$process->run(static function (string $type, string $buffer): void {
    fwrite($type === Process::ERR ? STDERR : STDOUT, $buffer);
});
$exit = $process->getExitCode() ?? 2;
echo $exit === 0 ? "\nOK (Pest bridge)\n" : "\nFAILURES! (Pest bridge)\n";
exit($exit);
