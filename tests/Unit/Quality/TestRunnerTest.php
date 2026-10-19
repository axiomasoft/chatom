<?php

declare(strict_types=1);

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/** @param list<string> $arguments */
function runSqliteTestRunner(array $arguments, int $exit = 0): Process
{
    $directory = sys_get_temp_dir().'/chatom-test-runner-'.bin2hex(random_bytes(6));
    $filesystem = new Filesystem;
    $filesystem->mkdir([$directory.'/scripts', $directory.'/bin', $directory.'/tests/Second path']);
    $filesystem->copy(dirname(__DIR__, 3).'/scripts/t', $directory.'/scripts/t');
    $filesystem->touch($directory.'/tests/FirstTest.php');
    $filesystem->dumpFile($directory.'/bin/php', <<<'BASH'
#!/usr/bin/env bash
printf '%s\0' "$@"
exit "$RUNNER_TEST_EXIT"
BASH);
    $filesystem->chmod($directory.'/bin/php', 0700);

    try {
        $process = new Process(['bash', 'scripts/t', 'sqlite', ...$arguments], $directory, [
            'PATH' => $directory.'/bin'.PATH_SEPARATOR.(getenv('PATH') ?: ''),
            'RUNNER_TEST_EXIT' => (string) $exit,
            'TEST_LOG_DIR' => 'var/logs with spaces',
        ]);
        $process->run();

        return $process;
    } finally {
        $filesystem->remove($directory);
    }
}

it('runs multiple SQLite test paths together without ParaTest and preserves Pest arguments', function (): void {
    $process = runSqliteTestRunner(['tests/FirstTest.php', 'tests/Second path', '--filter', 'selected test']);
    $arguments = explode("\0", rtrim($process->getOutput(), "\0"));

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($arguments)->toBe([
            '-d', 'memory_limit=1G', 'vendor/bin/pest', '--colors=never',
            '--log-junit', 'var/logs with spaces/sqlite-junit.xml',
            'tests/FirstTest.php', 'tests/Second path', '--filter', 'selected test',
        ]);
});

it('keeps parallel SQLite execution for a single path or the configured suite', function (array $arguments, string $workers): void {
    $process = runSqliteTestRunner($arguments);
    $forwarded = explode("\0", rtrim($process->getOutput(), "\0"));

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($forwarded)->toContain('--parallel', '--processes='.$workers, "--passthru-php='-d' 'memory_limit=1G'");
})->with([
    'default suite' => [[], '8'],
    'single file' => [['tests/FirstTest.php'], '8'],
    'single directory with a filter' => [['tests/Second path', '--filter', 'selected test'], '8'],
    'explicit worker count' => [['-j', '3', 'tests/FirstTest.php'], '3'],
]);

it('keeps explicit serial execution for SQLite', function (string $workers): void {
    $process = runSqliteTestRunner(['-j'.$workers, 'tests/FirstTest.php']);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and(explode("\0", $process->getOutput()))->not->toContain('--parallel');
})->with(['0', '1']);

it('returns the Pest failure when several SQLite paths are selected', function (): void {
    expect(runSqliteTestRunner(['tests/FirstTest.php', 'tests/Second path'], exit: 17)->getExitCode())->toBe(17);
});

/**
 * Runs scripts/t for a server engine against a stub of scripts/test-db.sh that reports its worker count and arguments.
 *
 * @param  list<string>  $arguments
 */
function runDatabaseTestRunner(string $engine, array $arguments, int $exit = 0): Process
{
    $directory = sys_get_temp_dir().'/chatom-test-runner-'.bin2hex(random_bytes(6));
    $filesystem = new Filesystem;
    $filesystem->mkdir([$directory.'/scripts', $directory.'/bin', $directory.'/tests/Second path']);
    $filesystem->copy(dirname(__DIR__, 3).'/scripts/t', $directory.'/scripts/t');
    $filesystem->touch($directory.'/tests/FirstTest.php');
    $filesystem->dumpFile($directory.'/scripts/test-db.sh', <<<'BASH'
printf '%s\0' "$DB_PARALLEL" "$@"
exit "$RUNNER_TEST_EXIT"
BASH);
    $filesystem->dumpFile($directory.'/bin/docker', "#!/usr/bin/env bash\nexit 0\n");
    $filesystem->chmod($directory.'/bin/docker', 0700);

    try {
        $process = new Process(['bash', 'scripts/t', $engine, ...$arguments], $directory, [
            'PATH' => $directory.'/bin'.PATH_SEPARATOR.(getenv('PATH') ?: ''),
            'RUNNER_TEST_EXIT' => (string) $exit,
        ]);
        $process->run();

        return $process;
    } finally {
        $filesystem->remove($directory);
    }
}

it('runs multiple server-engine test paths in one serial process and preserves Pest arguments', function (string $engine): void {
    $process = runDatabaseTestRunner($engine, ['tests/FirstTest.php', 'tests/Second path', '--filter', 'selected test']);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and(explode("\0", rtrim($process->getOutput(), "\0")))->toBe([
            '1', $engine, 'tests/FirstTest.php', 'tests/Second path', '--filter', 'selected test',
        ]);
})->with(['mysql', 'pgsql']);

it('keeps parallel server-engine execution for a single path or the configured suite', function (array $arguments, string $workers): void {
    $process = runDatabaseTestRunner('pgsql', $arguments);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and(explode("\0", $process->getOutput())[0])->toBe($workers);
})->with([
    'default suite' => [[], '12'],
    'single file' => [['tests/FirstTest.php'], '12'],
    'explicit worker count' => [['-j', '3', 'tests/FirstTest.php'], '3'],
]);

it('returns the Pest failure when several server-engine paths are selected', function (): void {
    expect(runDatabaseTestRunner('mysql', ['tests/FirstTest.php', 'tests/Second path'], exit: 17)->getExitCode())->toBe(17);
});
