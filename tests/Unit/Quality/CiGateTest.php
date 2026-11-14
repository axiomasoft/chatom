<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/** The gate script reads its input with jq, which every GitHub runner has; the PHP test images may not. */
function skipWithoutJq(): void
{
    $which = new Process(['sh', '-c', 'command -v jq']);
    $which->run();

    if (! $which->isSuccessful()) {
        test()->markTestSkipped('scripts/ci-gate.sh needs jq, which this environment lacks.');
    }
}

/** The jobs of ci.yml the gate stands for: all but the gate and the job that reports on it. */
function ciWorkflowJobs(): array
{
    $workflow = Yaml::parseFile(dirname(__DIR__, 3).'/.github/workflows/ci.yml');

    return array_values(array_diff(array_keys($workflow['jobs']), ['ci-gate', 'scheduled-failure']));
}

/** @param array<string, string> $results */
function ciGate(array $results, string $event = 'pull_request', string $qualityOnly = 'false', string $skipJs = 'false', ?string $codeqlRequired = 'true'): Process
{
    $needs = array_map(fn (string $result): array => ['result' => $result], $results);
    $process = new Process(['bash', dirname(__DIR__, 3).'/scripts/ci-gate.sh'], env: [
        'NEEDS_JSON' => json_encode($needs, JSON_THROW_ON_ERROR),
        'EVENT_NAME' => $event,
        'QUALITY_ONLY' => $qualityOnly,
        'SKIP_JS' => $skipJs,
        'CODEQL_REQUIRED' => $codeqlRequired,
    ]);
    $process->run();

    return $process;
}

it('needs exactly the jobs of ci.yml', function (): void {
    skipWithoutJq();

    $workflow = Yaml::parseFile(dirname(__DIR__, 3).'/.github/workflows/ci.yml');
    $needs = $workflow['jobs']['ci-gate']['needs'];

    expect($workflow['jobs']['ci-gate']['if'])->toContain('always()')
        ->and($needs)->toEqualCanonicalizing(ciWorkflowJobs())
        ->and(ciGate(array_fill_keys(ciWorkflowJobs(), 'success'))->getExitCode())->toBe(0);
});

it('fails on a failed, cancelled or unexpectedly skipped job', function (string $result): void {
    skipWithoutJq();

    $results = array_fill_keys(ciWorkflowJobs(), 'success');
    $results['test-mysql'] = $result;

    expect(ciGate($results, 'push')->getExitCode())->toBe(1);
})->with(['failure', 'cancelled', 'skipped']);

it('uses the same public or private opt-in policy for CodeQL and its aggregator', function (): void {
    $workflow = Yaml::parseFile(dirname(__DIR__, 3).'/.github/workflows/ci.yml');
    $policy = "\${{ !github.event.repository.private || vars.CHATOM_CODEQL_ENABLED == 'true' }}";

    expect($workflow['jobs']['codeql']['if'])->toBe($policy)
        ->and($workflow['jobs']['ci-gate']['steps'][1]['env']['CODEQL_REQUIRED'])->toBe($policy);
});

it('enforces the CodeQL result under the declared repository policy', function (?string $required, string $result, int $exit): void {
    skipWithoutJq();

    $results = [...array_fill_keys(ciWorkflowJobs(), 'success'), 'codeql' => $result];
    $process = ciGate($results, codeqlRequired: $required);

    expect($process->getExitCode())->toBe($exit, $process->getOutput());
})->with([
    'public or opted-in success' => ['true', 'success', 0],
    'public or opted-in skip' => ['true', 'skipped', 1],
    'public or opted-in failure' => ['true', 'failure', 1],
    'public or opted-in cancellation' => ['true', 'cancelled', 1],
    'private opt-out skip' => ['false', 'skipped', 0],
    'private opt-out completed analysis' => ['false', 'success', 0],
    'private opt-out does not mask failure' => ['false', 'failure', 1],
    'private opt-out does not mask cancellation' => ['false', 'cancelled', 1],
    'missing policy fails closed' => [null, 'skipped', 1],
    'empty policy fails closed' => ['', 'skipped', 1],
]);

it('keeps every other job required when private CodeQL is skipped', function (): void {
    skipWithoutJq();

    $results = [...array_fill_keys(ciWorkflowJobs(), 'success'), 'codeql' => 'skipped'];
    expect(ciGate($results, codeqlRequired: 'false')->getExitCode())->toBe(0);

    foreach (array_diff(ciWorkflowJobs(), ['codeql']) as $job) {
        $process = ciGate([...$results, $job => 'skipped'], codeqlRequired: 'false');
        expect($process->getExitCode())->toBe(1, $job.': '.$process->getOutput());
    }
});

it('does not drop CodeQL from needs when private analysis is disabled', function (): void {
    skipWithoutJq();

    $results = array_diff_key(array_fill_keys(ciWorkflowJobs(), 'success'), ['codeql' => true]);
    $process = ciGate($results, codeqlRequired: 'false');

    expect($process->getExitCode())->toBe(1)
        ->and($process->getOutput())->toContain('codeql', 'not among the jobs the gate needs');
});

it('rejects malformed CodeQL policy metadata even when every job succeeds', function (): void {
    skipWithoutJq();

    $process = ciGate(array_fill_keys(ciWorkflowJobs(), 'success'), codeqlRequired: 'disabled');
    expect($process->getExitCode())->toBe(1)
        ->and($process->getOutput())->toContain('invalid policy value');
});

it('accepts a skipped job only where the run expects the skip', function (): void {
    skipWithoutJq();

    $results = array_fill_keys(ciWorkflowJobs(), 'success');

    // `commits` exists on pull requests only.
    expect(ciGate([...$results, 'commits' => 'skipped'], 'push')->getExitCode())->toBe(0)
        ->and(ciGate([...$results, 'commits' => 'skipped'], 'pull_request')->getExitCode())->toBe(1);

    // A quality-only manual run skips the product jobs, and `js` only when it also reuses the JS evidence.
    $qualityOnly = [...$results, 'test' => 'skipped', 'test-postgres' => 'skipped', 'commits' => 'skipped'];
    expect(ciGate($qualityOnly, 'workflow_dispatch', 'true')->getExitCode())->toBe(0)
        ->and(ciGate([...$qualityOnly, 'js' => 'skipped'], 'workflow_dispatch', 'true')->getExitCode())->toBe(1)
        ->and(ciGate([...$qualityOnly, 'js' => 'skipped'], 'workflow_dispatch', 'true', 'true')->getExitCode())->toBe(0)
        ->and(ciGate([...$results, 'lint' => 'skipped'], 'workflow_dispatch', 'true')->getExitCode())->toBe(1);
});

it('fails when a job of the workflow is missing from the gate or the gate is unknown to a job', function (): void {
    skipWithoutJq();

    $results = array_fill_keys(ciWorkflowJobs(), 'success');
    $missing = array_diff_key($results, ['test-postgres' => true]);

    expect(ciGate($missing)->getExitCode())->toBe(1)
        ->and(ciGate($missing)->getOutput())->toContain('test-postgres')
        ->and(ciGate([...$results, 'unlisted' => 'success'])->getExitCode())->toBe(1)
        ->and(ciGate([])->getExitCode())->toBe(1);
});
