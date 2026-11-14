<?php

declare(strict_types=1);

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/** @param array<string, string> $environment */
function ciDbWorkers(array $arguments, array $environment = []): Process
{
    $process = new Process(['bash', dirname(__DIR__, 3).'/scripts/ci-db-workers.sh', ...$arguments], env: $environment);
    $process->run();

    return $process;
}

it('refuses what it cannot create safely before touching any server', function (): void {
    expect(ciDbWorkers(['pgsql', '0'], ['DB_DATABASE' => 'chatom_test'])->getExitCode())->toBe(2)
        ->and(ciDbWorkers(['pgsql', 'four'], ['DB_DATABASE' => 'chatom_test'])->getExitCode())->toBe(2)
        ->and(ciDbWorkers(['pgsql', '4'], ['DB_DATABASE' => 'chatom'])->getExitCode())->toBe(2)
        ->and(ciDbWorkers(['pgsql', '4'], ['DB_DATABASE' => 'chatom'])->getErrorOutput())->toContain('must end with _test')
        ->and(ciDbWorkers(['oracle', '4'], ['DB_DATABASE' => 'chatom_test'])->getExitCode())->toBe(2);
});

it('creates the databases the guard names for the workers the server jobs start', function (): void {
    $workflow = Yaml::parseFile(dirname(__DIR__, 3).'/.github/workflows/ci.yml');
    $steps = fn (string $job): string => json_encode($workflow['jobs'][$job]['steps'], JSON_THROW_ON_ERROR);

    foreach (['test-postgres' => 'pgsql', 'test-mysql' => 'mysql'] as $job => $engine) {
        // The number of databases must match the number of Pest processes, or a worker finds no database.
        preg_match('/ci-db-workers\.sh '.$engine.' (\d+)/', $steps($job), $created);
        preg_match('/--processes=(\d+)/', $steps($job), $processes);

        expect($created[1] ?? null)->not->toBeNull()->and($processes[1] ?? null)->toBe($created[1] ?? null);
    }
});

it('installs the core subprocess autoloader before either server suite', function (): void {
    $workflow = Yaml::parseFile(dirname(__DIR__, 3).'/.github/workflows/ci.yml');

    foreach (['test-postgres', 'test-mysql'] as $job) {
        $install = null;
        $suite = null;
        foreach ($workflow['jobs'][$job]['steps'] as $index => $step) {
            $run = $step['run'] ?? '';

            if (str_contains($run, 'composer --working-dir=packages/core install')) {
                expect($step['continue-on-error'] ?? false)->toBeFalse();
                $install = $index;
            }

            if (str_contains($run, 'ci-server-suite.php --configuration')) {
                $suite = $index;
            }
        }
        expect($install)->not->toBeNull()->and($suite)->not->toBeNull()->and($install)->toBeLessThan($suite);
    }
});

it('grants the MySQL test user escaped worker and nested database patterns', function (): void {
    $directory = sys_get_temp_dir().'/chatom-ci-mysql-grants-'.bin2hex(random_bytes(6));
    $filesystem = new Filesystem;
    $filesystem->mkdir($directory, 0700);

    try {
        file_put_contents($directory.'/mysql', "#!/bin/sh\nprintf '%s\\n' \"\$@\" >> \"\$CHATOM_GRANT_CAPTURE\"\n");
        chmod($directory.'/mysql', 0755);
        $process = ciDbWorkers(['mysql', '2'], [
            'PATH' => $directory.':'.getenv('PATH'),
            'CHATOM_GRANT_CAPTURE' => $directory.'/capture',
            'DB_HOST' => 'localhost', 'DB_PORT' => '3306', 'DB_DATABASE' => 'chatom_ci_test',
            'DB_USERNAME' => 'chatom', 'MYSQL_TEST_ROOT_PASSWORD' => 'test-only',
        ]);
        expect($process->getExitCode())->toBe(0);
        $commands = file_get_contents($directory.'/capture');
        expect($commands)->toContain('GRANT ALL ON `chatom\\_ci\\_w1\\_test`.*')
            ->toContain('GRANT ALL ON `chatom\\_ci\\_w2\\_test`.*')
            ->toContain('GRANT ALL ON `chatom\\_ci\\_w1\\_test\\_test\\_%`.*')
            ->toContain('GRANT ALL ON `chatom\\_ci\\_w2\\_test\\_test\\_%`.*');
    } finally {
        $filesystem->remove($directory);
    }
});
