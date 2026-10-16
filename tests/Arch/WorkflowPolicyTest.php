<?php

declare(strict_types=1);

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

    if (is_array($triggers) && array_key_exists('pull_request_target', $triggers) || $triggers === 'pull_request_target') {
        $violations[] = 'pull-request-target: trigger is forbidden';
    }

    foreach ($jobs as $id => $job) {
        if (($job['continue-on-error'] ?? false) === true) {
            $violations[] = "continue-on-error: job {$id}";
        }

        foreach ($job['steps'] ?? [] as $index => $step) {
            $where = "{$id}#{$index}";
            $uses = $step['uses'] ?? null;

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
                if (preg_match('~^(?:[a-z0-9-]+\.)+[a-z]+/[\w./-]+:[\w.-]+(?:@sha256:[0-9a-f]{64})?$~i', $token) === 1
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
]);

it('accepts a clean fixture', function (): void {
    expect(workflowViolations(parseWorkflow(dirname(__DIR__).'/Fixtures/Workflows/clean.yml')))->toBe([]);
});
