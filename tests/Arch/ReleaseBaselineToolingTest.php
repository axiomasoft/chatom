<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

const BASELINE_TOOLING_ROOT = __DIR__.'/../..';

/** Runs a tooling self-test with the PHP that runs this suite as `php` on PATH (the scripts call `php`, which may be older). */
function baselineToolingSelfTest(array $command): Process
{
    static $directory = null;

    if ($directory === null) {
        $directory = sys_get_temp_dir().'/chatom-php-'.bin2hex(random_bytes(6));
        mkdir($directory, 0700);
        symlink(PHP_BINARY, $directory.'/php');
        register_shutdown_function(static function () use ($directory): void {
            @unlink($directory.'/php');
            @rmdir($directory);
        });
    }
    $process = new Process($command, BASELINE_TOOLING_ROOT, ['PATH' => $directory.PATH_SEPARATOR.(getenv('PATH') ?: '')], timeout: 600);
    $process->run();

    return $process;
}

it('passes the self-test of each baseline tool', function (array $command, string $marker): void {
    $process = baselineToolingSelfTest($command);

    expect($process->getExitCode())->toBe(0, $process->getOutput().$process->getErrorOutput())
        ->and($process->getOutput())->toContain($marker);
})->with([
    'baseline-ref' => [[PHP_BINARY, 'scripts/release/baseline-ref.php', '--self-test'], 'baseline-ref self-test: ok'],
    'surface-diff' => [[PHP_BINARY, 'scripts/release/surface-diff.php', '--self-test'], 'surface-diff self-test: ok'],
    'bc-gate' => [['bash', 'scripts/release/bc-gate.sh', '--self-test'], 'bc-gate self-test: ok'],
]);

it('keeps the baseline tools off the plan and the environment', function (string $script): void {
    $source = (string) file_get_contents(BASELINE_TOOLING_ROOT.'/'.$script);

    expect($source)->not->toContain('plans/');
})->with(['scripts/release/baseline-ref.php', 'scripts/release/surface-diff.php', 'scripts/release/bc-gate.sh']);

it('does not let the resolver read the environment or files', function (): void {
    $source = (string) file_get_contents(BASELINE_TOOLING_ROOT.'/scripts/release/baseline-ref.php');

    expect($source)->not->toMatch('/\b(?:getenv|\$_ENV|\$_SERVER|file_get_contents|fopen|file_put_contents)\b/');
});

it('runs the bc job from the base SHA of a pull request and requires it in the aggregator', function (): void {
    $workflow = Yaml::parseFile(BASELINE_TOOLING_ROOT.'/.github/workflows/ci.yml');
    $job = $workflow['jobs']['bc'] ?? null;

    expect($job)->not->toBeNull()
        ->and($job)->not->toHaveKey('continue-on-error')
        ->and($workflow['jobs']['ci-gate']['needs'])->toContain('bc');

    $checkout = collect($job['steps'])->first(static fn (array $step): bool => str_starts_with($step['uses'] ?? '', 'actions/checkout@'));
    $compare = collect($job['steps'])->first(static fn (array $step): bool => str_contains($step['run'] ?? '', 'bc-gate.sh'));

    expect($checkout['with']['fetch-depth'])->toBe(0)
        ->and($compare['env']['BASE_SHA'])->toBe('${{ github.event.pull_request.base.sha }}')
        ->and($compare['run'])->toContain('git worktree add --detach var/bc-base "$BASE_SHA"')
        ->and($compare['run'])->toContain('git worktree remove --force var/bc-base')
        ->and($compare['run'])->not->toContain('|| true');

    // No script of the pull request may run before the gate picks the baseline: it could create a tag of its own.
    foreach ($job['steps'] as $step) {
        foreach (explode("\n", $step['run'] ?? '') as $line) {
            if (str_contains($line, 'composer ') && str_contains($line, ' install')) {
                expect($line)->toContain('--no-scripts');
            }
        }
    }

    $gate = (string) file_get_contents(BASELINE_TOOLING_ROOT.'/scripts/ci-gate.sh');

    expect($gate)->toMatch('/^product=\(.*\bbc\b.*\)$/m');
});

it('maps the baseline gate G10 to the bc job', function (): void {
    $map = json_decode((string) file_get_contents(BASELINE_TOOLING_ROOT.'/tests/Fixtures/Release/gate-map.json'), true, 512, JSON_THROW_ON_ERROR);

    expect($map['gates']['G10']['jobs'])->toContain('ci:bc')
        ->and($map['gates']['G3']['jobs'])->toContain('ci:bc');
});
