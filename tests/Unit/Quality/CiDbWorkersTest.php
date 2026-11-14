<?php

declare(strict_types=1);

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
