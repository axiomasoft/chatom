<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/**
 * The workflow security rules of the release gate, as violations of one parsed workflow.
 *
 * @return list<string> rule ids, each followed by the job it concerns
 */
function workflowViolations(array $workflow): array
{
    $violations = [];
    $jobs = $workflow['jobs'] ?? [];
    $triggers = $workflow['on'] ?? $workflow[true] ?? [];

    if (! array_key_exists('permissions', $workflow)) {
        $violations[] = 'permissions: missing top-level permissions';
    }

    $triggerNames = is_array($triggers) ? array_merge(array_keys($triggers), array_values($triggers)) : [$triggers];

    if (in_array('pull_request_target', $triggerNames, true)) {
        $violations[] = 'pull-request-target: trigger is forbidden';
    }

    foreach ($jobs as $id => $job) {
        if (($job['continue-on-error'] ?? false) !== false) {
            $violations[] = "continue-on-error: job {$id}";
        }

        $images = array_filter([$job['container'] ?? null, ...array_values($job['services'] ?? [])]);

        foreach ($images as $container) {
            $image = is_array($container) ? (string) ($container['image'] ?? '') : (string) $container;

            // postgres and mysql are matrix-driven database services (an accepted exception: the matrix picks the version); anything else is digest-pinned.
            if ($image !== '' && preg_match('/@sha256:[0-9a-f]{64}$/', $image) !== 1 && preg_match('/^(postgres|mysql):/', $image) !== 1) {
                $violations[] = "unpinned-image: service {$id}";
            }
        }

        foreach ($job['steps'] ?? [] as $index => $step) {
            $where = "{$id}#{$index}";
            $uses = $step['uses'] ?? null;

            if (($step['continue-on-error'] ?? false) !== false) {
                $violations[] = "continue-on-error: step {$where}";
            }

            if (is_string($uses) && ! str_starts_with($uses, './')) {
                if (str_starts_with($uses, 'docker://')) {
                    if (preg_match('/@sha256:[0-9a-f]{64}$/', $uses) !== 1) {
                        $violations[] = "unpinned-image: {$where}";
                    }
                } elseif (preg_match('/@[0-9a-f]{40}$/', $uses) !== 1) {
                    $violations[] = "unpinned-uses: {$where}";
                }

                if (str_starts_with($uses, 'actions/checkout@') && ($step['with']['persist-credentials'] ?? null) !== false) {
                    $violations[] = "checkout-credentials: {$where}";
                }
            }

            foreach (preg_split('/\s+/', (string) ($step['run'] ?? '')) ?: [] as $token) {
                if (preg_match('~^(?:[a-z0-9-]+(?:\.[a-z0-9-]+)*/)?[\w-]+/[\w./-]+:[\w.-]+(?:@sha256:[0-9a-f]{64})?$~i', $token) === 1
                    && str_contains((string) $step['run'], 'docker ')
                    && ! str_contains($token, '@sha256:')) {
                    $violations[] = "unpinned-image: {$where}";
                }
            }
        }
    }

    if (isset($jobs['ci-gate'])) {
        $needed = $jobs['ci-gate']['needs'] ?? [];
        $needed = is_array($needed) ? $needed : [$needed];
        $expected = array_values(array_diff(array_keys($jobs), ['ci-gate', 'scheduled-failure']));
        sort($needed);
        sort($expected);

        if ($needed !== $expected) {
            $violations[] = 'gate-needs: ci-gate.needs differs from the jobs of the workflow ('.implode(',', array_merge(array_diff($expected, $needed), array_diff($needed, $expected))).')';
        }
    }

    return $violations;
}

function parseWorkflow(string $file): array
{
    return Yaml::parseFile($file);
}

it('configures an isolated package suite for every Composer package', function (): void {
    $root = dirname(__DIR__, 2);
    $jobs = parseWorkflow($root.'/.github/workflows/ci.yml')['jobs'];
    $job = $jobs['packages'];
    $packages = array_map(static fn (string $manifest): string => basename(dirname($manifest)), glob($root.'/packages/*/composer.json') ?: []);
    $discovery = array_values(array_filter($jobs['lint']['steps'], static fn (array $step): bool => ($step['id'] ?? '') === 'packages'));

    expect($job['needs'])->toContain('test', 'lint')
        ->and($job['strategy']['matrix'])->toBe('${{ fromJSON(needs.lint.outputs.package_matrix) }}')
        ->and($jobs['lint']['outputs']['package_matrix'])->toBe('${{ steps.packages.outputs.matrix }}')
        ->and($discovery)->toHaveCount(1)
        ->and(array_filter($job['steps'], static fn (array $step): bool => ($step['run'] ?? '') === 'bash scripts/test-packages.sh'
            && ($step['env']['CHATOM_TEST_PACKAGES'] ?? '') === '${{ matrix.package }}'))->toHaveCount(1);

    $directory = sys_get_temp_dir().'/chatom-package-matrix-'.bin2hex(random_bytes(6));
    $extra = 'matrix-probe-'.bin2hex(random_bytes(4));
    mkdir($directory, 0700);

    try {
        foreach ([...$packages, $extra] as $package) {
            mkdir($directory.'/packages/'.$package, 0700, true);
            file_put_contents($directory.'/packages/'.$package.'/composer.json', '{}');
        }

        $output = $directory.'/output';
        $process = new Process(['bash', '-euc', $discovery[0]['run']], $directory, ['GITHUB_OUTPUT' => $output]);
        $process->mustRun();
        $matrix = json_decode(substr(trim((string) file_get_contents($output)), strlen('matrix=')), true, flags: JSON_THROW_ON_ERROR);

        expect($matrix['package'])->toEqualCanonicalizing([...$packages, $extra]);
    } finally {
        foreach (glob($directory.'/packages/*/composer.json') ?: [] as $manifest) {
            unlink($manifest);
            rmdir(dirname($manifest));
        }

        if (is_file($directory.'/output')) {
            unlink($directory.'/output');
        }
        rmdir($directory.'/packages');
        rmdir($directory);
    }
});

it('keeps every real workflow within the security rules', function (string $file): void {
    expect(workflowViolations(parseWorkflow($file)))->toBe([]);
})->with(fn (): array => array_map(
    static fn (string $file): array => [$file],
    glob(dirname(__DIR__, 2).'/.github/workflows/*.yml') ?: [],
));

it('catches each violation on its negative fixture', function (string $fixture, string $rule): void {
    $violations = workflowViolations(parseWorkflow(dirname(__DIR__).'/Fixtures/Workflows/'.$fixture.'.yml'));

    expect($violations)->not->toBe([])
        ->and(array_filter($violations, static fn (string $v): bool => str_starts_with($v, $rule.':')))->not->toBe([]);
})->with([
    ['unpinned-uses', 'unpinned-uses'],
    ['missing-permissions', 'permissions'],
    ['continue-on-error', 'continue-on-error'],
    ['pull-request-target', 'pull-request-target'],
    ['gate-missing-job', 'gate-needs'],
    ['unpinned-image', 'unpinned-image'],
    ['checkout-credentials', 'checkout-credentials'],
    ['pull-request-target-list', 'pull-request-target'],
    ['step-continue-on-error', 'continue-on-error'],
    ['unpinned-service', 'unpinned-image'],
    ['unpinned-bare-image', 'unpinned-image'],
]);

it('accepts a clean fixture', function (): void {
    expect(workflowViolations(parseWorkflow(dirname(__DIR__).'/Fixtures/Workflows/clean.yml')))->toBe([]);
});
