<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;

const RELEASE_GATE_ROOT = __DIR__.'/../..';
const RELEASE_GATE_MAP = __DIR__.'/../Fixtures/Release/gate-map.json';
const RELEASE_GATE_TAG_PATTERNS = ['v*', 'candidate/*'];
// Jobs of ci.yml that no gate of the map stands for: the PR-only commit check, the aggregator itself and the issue reporter.
const RELEASE_GATE_UNMAPPED_CI_JOBS = ['commits', 'ci-gate', 'scheduled-failure'];
const RELEASE_GATE_CODEQL_IF = "!github.event.repository.private || vars.CHATOM_CODEQL_ENABLED == 'true'";

/**
 * `if:` expressions of a mapped job that still run on a push of a `v*` or `candidate/*` tag, per workflow. An expression
 * outside this list may skip the job on a tag, so the map refuses it.
 *
 * - ci: the quality_only/skip_js ones read inputs of a manual run, which scripts/ci-gate.sh refuses on a tag ref; the aggregator
 *   runs `always()` so that it judges the result of every job it needs. The exact CodeQL repository policy is accepted
 *   separately for that job alone; it cannot make another mapped job optional.
 * - quality: the planner plans the full security and consistency zones on a tag, so `has_scope` is true; `infrastructure_only` is a dispatch input.
 * - bench: the smoke job runs on every push (a tag), as well as on pull requests and the A/A dispatch.
 */
const RELEASE_GATE_TAG_SAFE_IF = [
    'ci' => ['!inputs.quality_only', '!inputs.quality_only || !inputs.skip_js', 'always()'],
    'quality' => ["needs.planner.outputs.has_scope == 'true' && !inputs.infrastructure_only"],
    'bench' => ["github.event_name == 'pull_request' || github.event_name == 'push' || (github.event_name == 'workflow_dispatch' && inputs.aa)"],
    'docs' => [],
];

/** @return array<string, mixed> */
function releaseGateMap(): array
{
    return json_decode((string) file_get_contents(RELEASE_GATE_MAP), true, 512, JSON_THROW_ON_ERROR);
}

/**
 * @param  array<string, mixed>  $map
 * @return array<string, array<string, mixed>> parsed workflow by name
 */
function releaseGateWorkflows(array $map): array
{
    $workflows = [];

    foreach ($map['workflows'] as $name => $path) {
        $workflows[$name] = Yaml::parseFile(RELEASE_GATE_ROOT.'/'.$path);
    }

    return $workflows;
}

/** @param  array<string, mixed>  $workflow */
function releaseGatePushTags(array $workflow): array
{
    $triggers = $workflow['on'] ?? $workflow[true] ?? [];

    return is_array($triggers) ? (array) ($triggers['push']['tags'] ?? []) : [];
}

function releaseGateNormalize(string $expression): string
{
    $expression = trim($expression);

    if (preg_match('/^\$\{\{\s*(.*?)\s*\}\}$/s', $expression, $match) === 1) {
        $expression = $match[1];
    }

    return (string) preg_replace('/\s+/', ' ', $expression);
}

/** The first token of a gate command must be a repository file, or one of the tools below checked against its manifest. */
function releaseGateLocalViolations(string $gate, string $command): array
{
    $tokens = preg_split('/\s+/', trim($command)) ?: [];
    $tool = (string) array_shift($tokens);
    $violations = [];
    $missing = static fn (string $what): string => "local-missing: {$gate} `{$command}` ({$what})";

    if ($tool === 'composer') {
        $directory = '';

        foreach ($tokens as $index => $token) {
            if (str_starts_with($token, '--working-dir=')) {
                $directory = substr($token, strlen('--working-dir=')).'/';
                unset($tokens[$index]);
            }
        }
        $script = (string) (array_values(array_filter($tokens, static fn (string $token): bool => ! str_starts_with($token, '-')))[0] ?? '');
        $manifest = RELEASE_GATE_ROOT.'/'.$directory.'composer.json';
        $scripts = is_file($manifest) ? (json_decode((string) file_get_contents($manifest), true, 512, JSON_THROW_ON_ERROR)['scripts'] ?? []) : [];

        if ($script === '' || ! array_key_exists($script, $scripts)) {
            $violations[] = $missing("composer script `{$script}` of {$directory}composer.json");
        }
    } elseif ($tool === 'pnpm') {
        $scripts = json_decode((string) file_get_contents(RELEASE_GATE_ROOT.'/package.json'), true, 512, JSON_THROW_ON_ERROR)['scripts'] ?? [];

        if (! array_key_exists((string) ($tokens[0] ?? ''), $scripts)) {
            $violations[] = $missing('pnpm script of package.json');
        }
    } else {
        $path = in_array($tool, ['bash', 'php', 'php8.4', 'php8.5'], true) ? (string) ($tokens[0] ?? '') : $tool;

        if ($path === '' || ! is_file(RELEASE_GATE_ROOT.'/'.$path)) {
            $violations[] = $missing("file `{$path}`");
        }
    }

    foreach ($tokens as $token) {
        if (str_starts_with($token, '--testsuite=')
            && ! str_contains((string) file_get_contents(RELEASE_GATE_ROOT.'/phpunit.xml'), '<testsuite name="'.substr($token, strlen('--testsuite=')).'"')) {
            $violations[] = $missing("unknown {$token}");
        }
    }

    return $violations;
}

/**
 * The rules of the gate map, as violations of one map against the parsed workflows and the text of scripts/ci-gate.sh.
 *
 * @param  array<string, mixed>  $map
 * @param  array<string, array<string, mixed>>  $workflows
 * @return list<string> rule ids, each followed by what it concerns
 */
function releaseGateViolations(array $map, array $workflows, string $gateScript): array
{
    $violations = [];

    if (($map['schema'] ?? null) !== 'chatom-release-gate-map/1') {
        $violations[] = 'schema: chatom-release-gate-map/1 expected';
    }

    foreach ($map['required_workflows'] ?? [] as $name) {
        if (! isset($workflows[$name])) {
            $violations[] = "workflow-unknown: {$name}";

            continue;
        }

        foreach (RELEASE_GATE_TAG_PATTERNS as $pattern) {
            if (! in_array($pattern, releaseGatePushTags($workflows[$name]), true)) {
                $violations[] = "tag-trigger: {$name} lacks push.tags {$pattern}";
            }
        }
    }

    $gates = $map['gates'] ?? [];
    $mapped = [];

    foreach (range(1, 12) as $number) {
        $gate = 'G'.$number;

        if (! isset($gates[$gate])) {
            $violations[] = "gate-missing: {$gate}";
        } elseif (($gates[$gate]['jobs'] ?? []) === []) {
            $violations[] = "gate-no-jobs: {$gate}";
        }
    }

    $aggregated = (array) ($workflows['ci']['jobs']['ci-gate']['needs'] ?? []);

    foreach ($gates as $gate => $row) {
        foreach ($row['jobs'] ?? [] as $reference) {
            $mapped[$reference] = true;
            [$name, $job] = array_pad(explode(':', (string) $reference, 2), 2, '');
            $definition = $workflows[$name]['jobs'][$job] ?? null;

            if ($definition === null) {
                $violations[] = "job-missing: {$gate} {$reference}";

                continue;
            }

            if ($name === 'ci' && $job !== 'ci-gate' && ! in_array($job, $aggregated, true)) {
                $violations[] = "job-outside-aggregator: {$gate} {$reference}";
            }

            if ($name === 'ci' && $job !== 'ci-gate' && ! preg_match('/(?<![\w-])'.preg_quote($job, '/').'(?![\w-])/', $gateScript)) {
                $violations[] = "gate-script-unknown-job: {$gate} {$reference}";
            }

            $condition = isset($definition['if']) ? releaseGateNormalize((string) $definition['if']) : null;
            $codeqlPolicy = $name === 'ci' && $job === 'codeql' && $condition === RELEASE_GATE_CODEQL_IF;

            if ($condition !== null && ! $codeqlPolicy && ! in_array($condition, RELEASE_GATE_TAG_SAFE_IF[$name] ?? [], true)) {
                $violations[] = "job-skipped-on-tag: {$gate} {$reference} has `if: ".releaseGateNormalize((string) $definition['if']).'`';
            }
        }

        foreach ($row['local'] ?? [] as $command) {
            array_push($violations, ...releaseGateLocalViolations((string) $gate, (string) $command));
        }
    }

    foreach (array_keys($workflows['ci']['jobs'] ?? []) as $job) {
        if (! in_array($job, RELEASE_GATE_UNMAPPED_CI_JOBS, true) && ! isset($mapped['ci:'.$job])) {
            $violations[] = "orphan-ci-job: ci:{$job} backs no gate";
        }
    }

    return $violations;
}

function releaseGateScript(): string
{
    return (string) file_get_contents(RELEASE_GATE_ROOT.'/scripts/ci-gate.sh');
}

/**
 * Runs scripts/ci-gate.sh the way the ci-gate job does.
 *
 * @param  array<string, string>  $results  job id => needs result
 * @param  array<string, string>  $env
 * @return array{int, string}
 */
function releaseGateRun(array $results, array $env): array
{
    $needs = [];

    foreach ($results as $job => $result) {
        $needs[$job] = ['result' => $result];
    }
    $process = proc_open(['bash', RELEASE_GATE_ROOT.'/scripts/ci-gate.sh'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, [
        'PATH' => (string) getenv('PATH'),
        'NEEDS_JSON' => json_encode($needs, JSON_THROW_ON_ERROR),
    ] + $env);
    $output = (string) stream_get_contents($pipes[1]).(string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $output];
}

/** @return array<string, string> every job of the ci-gate needs, successful */
function releaseGateAllSuccess(): array
{
    $needs = releaseGateWorkflows(releaseGateMap())['ci']['jobs']['ci-gate']['needs'];

    return array_fill_keys($needs, 'success');
}

it('maps every gate to existing, aggregated, tag-running jobs', function (): void {
    $map = releaseGateMap();

    expect(releaseGateViolations($map, releaseGateWorkflows($map), releaseGateScript()))->toBe([]);
});

it('gives each of G1 to G12 at least one job and a title', function (): void {
    $gates = releaseGateMap()['gates'];

    expect(array_keys($gates))->toBe(array_map(static fn (int $n): string => 'G'.$n, range(1, 12)));

    foreach ($gates as $gate => $row) {
        expect($row['title'])->not->toBe('', $gate)
            ->and($row['jobs'])->not->toBe([], $gate);
    }
});

it('runs every required workflow on release tags with the same two patterns', function (string $name): void {
    $map = releaseGateMap();

    expect(releaseGatePushTags(releaseGateWorkflows($map)[$name]))->toBe(RELEASE_GATE_TAG_PATTERNS);
})->with(['ci', 'quality', 'bench', 'docs']);

it('catches each violation on a changed copy of the map', function (callable $change, string $rule): void {
    $map = releaseGateMap();
    $workflows = releaseGateWorkflows($map);
    [$map, $workflows] = $change($map, $workflows);

    $violations = releaseGateViolations($map, $workflows, releaseGateScript());

    expect($violations)->not->toBe([])
        ->and(array_filter($violations, static fn (string $violation): bool => str_starts_with($violation, $rule.':')))->not->toBe([]);
})->with([
    'unknown job' => [static function (array $map, array $workflows): array {
        $map['gates']['G1']['jobs'][] = 'ci:no-such-job';

        return [$map, $workflows];
    }, 'job-missing'],
    'unknown workflow' => [static function (array $map, array $workflows): array {
        $map['gates']['G1']['jobs'][] = 'release:build';

        return [$map, $workflows];
    }, 'job-missing'],
    'skipped gate' => [static function (array $map, array $workflows): array {
        unset($map['gates']['G7']);

        return [$map, $workflows];
    }, 'gate-missing'],
    'gate without jobs' => [static function (array $map, array $workflows): array {
        $map['gates']['G11']['jobs'] = [];

        return [$map, $workflows];
    }, 'gate-no-jobs'],
    'job outside the aggregator' => [static function (array $map, array $workflows): array {
        $map['gates']['G2']['jobs'][] = 'ci:scheduled-failure';

        return [$map, $workflows];
    }, 'job-outside-aggregator'],
    'job dropped from the aggregator' => [static function (array $map, array $workflows): array {
        $workflows['ci']['jobs']['ci-gate']['needs'] = array_values(array_diff($workflows['ci']['jobs']['ci-gate']['needs'], ['test']));

        return [$map, $workflows];
    }, 'job-outside-aggregator'],
    'ci job backing no gate' => [static function (array $map, array $workflows): array {
        $workflows['ci']['jobs']['new-check'] = ['runs-on' => 'ubuntu-latest'];

        return [$map, $workflows];
    }, 'orphan-ci-job'],
    'tag trigger removed' => [static function (array $map, array $workflows): array {
        unset($workflows['bench']['on']['push'], $workflows['bench'][true]);

        return [$map, $workflows];
    }, 'tag-trigger'],
    'one tag pattern removed' => [static function (array $map, array $workflows): array {
        $workflows['quality']['on']['push']['tags'] = ['v*'];

        return [$map, $workflows];
    }, 'tag-trigger'],
    'job skipped on a tag' => [static function (array $map, array $workflows): array {
        $workflows['docs']['jobs']['build']['if'] = "\${{ github.event_name == 'pull_request' }}";

        return [$map, $workflows];
    }, 'job-skipped-on-tag'],
    'CodeQL policy cannot skip another required job' => [static function (array $map, array $workflows): array {
        $workflows['ci']['jobs']['security']['if'] = RELEASE_GATE_CODEQL_IF;

        return [$map, $workflows];
    }, 'job-skipped-on-tag'],
    'CodeQL cannot opt out on public repositories' => [static function (array $map, array $workflows): array {
        $workflows['ci']['jobs']['codeql']['if'] = "vars.CHATOM_CODEQL_ENABLED == 'true'";

        return [$map, $workflows];
    }, 'job-skipped-on-tag'],
    'local command without a script' => [static function (array $map, array $workflows): array {
        $map['gates']['G12']['local'][] = 'bash scripts/no-such-script.sh';

        return [$map, $workflows];
    }, 'local-missing'],
    'local composer script that does not exist' => [static function (array $map, array $workflows): array {
        $map['gates']['G12']['local'][] = 'composer no-such-script';

        return [$map, $workflows];
    }, 'local-missing'],
    'local unknown test suite' => [static function (array $map, array $workflows): array {
        $map['gates']['G2']['local'][] = 'vendor/bin/pest --testsuite=NoSuchSuite';

        return [$map, $workflows];
    }, 'local-missing'],
    'wrong schema' => [static function (array $map, array $workflows): array {
        $map['schema'] = 'chatom-release-gate-map/2';

        return [$map, $workflows];
    }, 'schema'],
]);

it('lets a release tag skip only the pull-request commit check in the aggregator', function (): void {
    $tag = ['EVENT_NAME' => 'push', 'GITHUB_REF' => 'refs/tags/candidate/1.0.0-1'];
    $results = releaseGateAllSuccess();
    $results['commits'] = 'skipped';

    [$exit, $output] = releaseGateRun($results, $tag);
    expect($exit)->toBe(0, $output);

    foreach (array_diff(array_keys($results), ['commits']) as $job) {
        [$exit, $output] = releaseGateRun([$job => 'skipped'] + $results, $tag);
        expect($exit)->toBe(1, "{$job} skipped on a tag: {$output}");
    }
});

it('limits the private CodeQL tag exception to that job and the PR commit check', function (): void {
    $tag = ['EVENT_NAME' => 'push', 'GITHUB_REF' => 'refs/tags/candidate/1.0.0-1', 'CODEQL_REQUIRED' => 'false'];
    $results = [...releaseGateAllSuccess(), 'commits' => 'skipped', 'codeql' => 'skipped'];

    [$exit, $output] = releaseGateRun($results, $tag);
    expect($exit)->toBe(0, $output);

    foreach (array_diff(array_keys($results), ['commits', 'codeql']) as $job) {
        [$exit, $output] = releaseGateRun([$job => 'skipped'] + $results, $tag);
        expect($exit)->toBe(1, "{$job} skipped on a private tag: {$output}");
    }
});

it('refuses a quality-only run on a tag ref, with or without reused JS evidence', function (bool $skipJs): void {
    $results = releaseGateAllSuccess();
    // What a quality-only dispatch skips: every product job (and the JS clients when their evidence is reused).
    $skipped = ['commits', 'test', 'coverage', 'consumer-install', 'consumer-install-postgres', 'laravel-reference-consumer', 'typescript-reference-consumer', 'test-postgres', 'packages-postgres', 'packages-mysql', 'gate-sensitivity', 'packages', 'test-mysql', 'security'];

    foreach ($skipJs ? [...$skipped, 'js'] : $skipped as $job) {
        $results[$job] = 'skipped';
    }
    $flags = ['EVENT_NAME' => 'workflow_dispatch', 'QUALITY_ONLY' => 'true', 'SKIP_JS' => $skipJs ? 'true' : 'false'];

    foreach (['refs/tags/candidate/1.0.0-1', 'refs/tags/v1.0.0'] as $ref) {
        [$exit, $output] = releaseGateRun($results, ['GITHUB_REF' => $ref] + $flags);
        expect($exit)->toBe(1, "{$ref}: {$output}");
    }

    // The same skips on a branch stay a legitimate quality-only run.
    [$exit, $output] = releaseGateRun($results, ['GITHUB_REF' => 'refs/heads/main'] + $flags);
    expect($exit)->toBe(0, $output);
})->with([false, true]);
