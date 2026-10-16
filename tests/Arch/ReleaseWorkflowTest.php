<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

const RELEASE_WORKFLOW_ROOT = __DIR__.'/../..';

/** @return array<string, mixed> */
function releaseWorkflow(): array
{
    return Yaml::parseFile(RELEASE_WORKFLOW_ROOT.'/.github/workflows/release.yml');
}

/** A directory whose `php` is the PHP that runs this suite: the scripts call `php`, which may be an older one on PATH. */
function releaseWorkflowPhpDirectory(): string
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

    return $directory;
}

/** Runs a command with the PHP that runs this suite first on PATH, as the scripts call `php`. */
function releaseWorkflowRun(array $command, array $env = []): Process
{
    $process = new Process($command, RELEASE_WORKFLOW_ROOT, ['PATH' => releaseWorkflowPhpDirectory().PATH_SEPARATOR.(getenv('PATH') ?: '')] + $env, timeout: 600);
    $process->run();

    return $process;
}

/** @return list<string> the shell text of a job's steps */
function releaseJobRuns(array $job): array
{
    return array_values(array_filter(array_map(static fn (array $step): string => (string) ($step['run'] ?? ''), $job['steps'])));
}

it('runs on a v* tag push and a dispatch that names an existing tag, with no default permission', function (): void {
    $workflow = releaseWorkflow();
    $triggers = $workflow['on'] ?? $workflow[true];

    expect(array_keys($triggers))->toBe(['push', 'workflow_dispatch'])
        ->and($triggers['push'])->toBe(['tags' => ['v*']])
        ->and(array_keys($triggers['workflow_dispatch']['inputs']))->toBe(['tag'])
        ->and($triggers['workflow_dispatch']['inputs']['tag']['required'])->toBeTrue()
        ->and($workflow['permissions'])->toBe([])
        ->and(array_keys($workflow['jobs']))->toBe(['qualify', 'build', 'release']);
});

it('chains qualify, build and release, and the release waits for the owner environment', function (): void {
    $jobs = releaseWorkflow()['jobs'];

    expect($jobs['qualify'])->not->toHaveKey('needs')
        ->and($jobs['build']['needs'])->toBe('qualify')
        ->and($jobs['release']['needs'])->toContain('build')
        ->and($jobs['release']['needs'])->toContain('qualify')
        ->and($jobs['release']['environment'])->toBe('release');
});

it('gives each job only the permissions it needs', function (): void {
    $jobs = releaseWorkflow()['jobs'];

    expect($jobs['qualify']['permissions'])->toBe(['contents' => 'read', 'actions' => 'read'])
        ->and($jobs['build']['permissions'])->toBe(['contents' => 'read', 'id-token' => 'write', 'attestations' => 'write'])
        ->and($jobs['release']['permissions'])->toBe(['contents' => 'write', 'attestations' => 'read']);
});

it('checks the version and the qualification before anything is built', function (): void {
    $qualify = releaseJobRuns(releaseWorkflow()['jobs']['qualify']);
    $text = implode("\n", $qualify);

    expect($text)->toContain('scripts/release/check-version.php')
        ->and($text)->toContain('scripts/release/verify-qualified.sh')
        ->and(strpos($text, 'check-version.php'))->toBeLessThan(strpos($text, 'verify-qualified.sh'));

    $build = releaseWorkflow()['jobs']['build'];
    $text = implode("\n", releaseJobRuns($build));

    expect($text)->not->toContain('verify-qualified')
        ->and($text)->toContain('scripts/release/build-archives.sh')
        ->and($build['needs'])->toBe('qualify');
});

it('releases the tagged commit, and a dispatch only from the tag itself', function (): void {
    $qualify = releaseWorkflow()['jobs']['qualify'];
    $checkout = collect($qualify['steps'])->first(static fn (array $step): bool => str_starts_with($step['uses'] ?? '', 'actions/checkout@'));
    $identity = collect($qualify['steps'])->first(static fn (array $step): bool => ($step['id'] ?? '') === 'identity');

    expect($checkout['with']['ref'])->toBe('${{ github.ref }}')
        ->and($identity['run'])->toContain('[[ "$REF" == "refs/tags/$TAG" ]]');
});

it('builds the release from the qualified commit, never from a moving ref', function (): void {
    $jobs = releaseWorkflow()['jobs'];

    foreach (['build', 'release'] as $name) {
        $checkout = collect($jobs[$name]['steps'])->first(static fn (array $step): bool => str_starts_with($step['uses'] ?? '', 'actions/checkout@'));

        expect($checkout['with']['ref'])->toBe('${{ needs.qualify.outputs.sha }}')
            ->and($checkout['with']['persist-credentials'])->toBeFalse();
    }
});

it('attests the checksummed archives in the build job', function (): void {
    $steps = releaseWorkflow()['jobs']['build']['steps'];
    $attest = collect($steps)->first(static fn (array $step): bool => str_starts_with($step['uses'] ?? '', 'actions/attest-build-provenance@'));
    $upload = collect($steps)->first(static fn (array $step): bool => str_starts_with($step['uses'] ?? '', 'actions/upload-artifact@'));

    expect($attest['with']['subject-checksums'])->toBe('dist/release/SHA256SUMS')
        ->and($upload['with']['if-no-files-found'])->toBe('error')
        ->and(array_search($attest, $steps, true))->toBeLessThan(array_search($upload, $steps, true));
});

it('keeps secrets and caches out of the build and forbids the unsafe constructs everywhere', function (): void {
    $source = (string) file_get_contents(RELEASE_WORKFLOW_ROOT.'/.github/workflows/release.yml');
    $build = releaseWorkflow()['jobs']['build'];

    expect(json_encode($build))->not->toContain('secrets.')
        ->and(json_encode($build))->not->toContain('GH_TOKEN')
        ->and(json_encode($build))->not->toContain('actions/cache')
        ->and($source)->not->toContain('continue-on-error')
        ->and($source)->not->toContain('pull_request_target')
        ->and($source)->not->toContain('secrets.')
        ->and($source)->not->toContain('|| true')
        ->and($source)->not->toContain('npm publish')
        ->and($source)->not->toContain('packagist');
});

it('publishes with gh release create --verify-tag after checking the archives', function (): void {
    $runs = implode("\n", releaseJobRuns(releaseWorkflow()['jobs']['release']));

    expect($runs)->toContain('gh release create "$TAG" --verify-tag')
        ->and($runs)->toContain('sha256sum --check SHA256SUMS')
        ->and($runs)->toContain('gh attestation verify')
        ->and($runs)->toContain('gh release view "$TAG"')
        ->and(strpos($runs, 'sha256sum --check'))->toBeLessThan(strpos($runs, 'gh release create'));
});

it('is covered by the workflow policy glob', function (): void {
    $files = array_map('basename', glob(RELEASE_WORKFLOW_ROOT.'/.github/workflows/*.yml') ?: []);

    expect($files)->toContain('release.yml');
});

it('passes the self-test of each release tool', function (array $command, string $marker): void {
    $process = releaseWorkflowRun($command);

    expect($process->getExitCode())->toBe(0, $process->getOutput().$process->getErrorOutput())
        ->and($process->getOutput())->toContain($marker);
})->with([
    'check-version' => [[PHP_BINARY, 'scripts/release/check-version.php', '--self-test'], 'check-version self-test: ok'],
    'verify-qualified' => [['bash', 'scripts/release/verify-qualified.sh', '--self-test'], 'verify-qualified self-test: ok'],
    'ci-receipt' => [['bash', 'scripts/release/ci-receipt.sh', '--self-test'], 'ci-receipt self-test: ok'],
]);

it('keeps the release tools off the plan', function (string $script): void {
    expect((string) file_get_contents(RELEASE_WORKFLOW_ROOT.'/'.$script))->not->toContain('plans/');
})->with([
    'scripts/release/check-version.php', 'scripts/release/verify-qualified.sh', 'scripts/release/build-archives.sh',
    'scripts/release/ci-receipt.sh', 'scripts/release/release-notes.sh', 'scripts/release/gh-api.sh', '.github/workflows/release.yml',
]);

it('builds the Composer archives with the builder of the consumer jobs, to the same bytes every time', function (): void {
    $script = (string) file_get_contents(RELEASE_WORKFLOW_ROOT.'/scripts/release/build-archives.sh');

    expect($script)->toContain('source "$ROOT/scripts/consumer-archive.sh"')
        ->and($script)->toContain('stage_package_archive "$ROOT/packages/core" "axiomasoft-chatom"')
        ->and($script)->not->toContain('composer archive');

    $directory = sys_get_temp_dir().'/chatom-release-test-'.bin2hex(random_bytes(6));
    $sums = [];

    try {
        foreach (['a', 'b'] as $run) {
            $process = releaseWorkflowRun(['bash', 'scripts/release/build-archives.sh', $directory.'/'.$run, '--composer-only']);
            expect($process->getExitCode())->toBe(0, $process->getOutput().$process->getErrorOutput());
            $sums[$run] = (string) file_get_contents($directory.'/'.$run.'/SHA256SUMS');
        }
        $check = new Process(['sha256sum', '--check', 'SHA256SUMS'], $directory.'/a');
        $check->run();

        expect($sums['a'])->toBe($sums['b'])
            ->and($sums['a'])->toContain('axiomasoft-chatom-')
            ->and($sums['a'])->toContain('axiomasoft-chatom-testkit-')
            ->and($sums['a'])->not->toContain('.tgz')
            ->and($check->getExitCode())->toBe(0);

        // A consumer receipt of the very same tree records the same archive hash. A receipt of an older tree says nothing
        // about this one, so only receipts whose recorded source hash is the current one are compared.
        require_once RELEASE_WORKFLOW_ROOT.'/scripts/package-source-hash.php';
        $source = chatomPackageSourceHash(RELEASE_WORKFLOW_ROOT.'/packages/core');
        $hashes = [];

        foreach (preg_split('/\R/', trim($sums['a'])) ?: [] as $line) {
            [$hash, $file] = preg_split('/\s+/', $line);
            $hashes[$file] = $hash;
        }

        foreach (glob(RELEASE_WORKFLOW_ROOT.'/tests/Consumer*/**/receipts/*.json') ?: [] as $file) {
            $receipt = json_decode((string) file_get_contents($file), true) ?: [];

            if (($receipt['source_sha256']['axiomasoft/chatom'] ?? null) !== $source) {
                continue;
            }

            foreach ($receipt['artifact_sha256'] ?? [] as $archive => $hash) {
                if (isset($hashes[$archive])) {
                    expect($hash)->toBe($hashes[$archive], $file);
                }
            }
        }
    } finally {
        if (is_dir($directory)) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
                $file->isDir() && ! $file->isLink() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
            }
            @rmdir($directory);
        }
    }
});

it('takes the release notes from the version section of the changelog and refuses an empty one', function (): void {
    $changelog = tempnam(sys_get_temp_dir(), 'chatom-changelog-');
    file_put_contents($changelog, "# Changelog\n\n## [Unreleased]\n\nNext.\n\n## [1.2.3] - 2026-01-01\n\n### Added\n\n- Thing.\n\n## [1.2.2] - 2025-12-01\n\n- Old.\n\n## [1.2.1] - 2025-11-01\n");

    try {
        $notes = releaseWorkflowRun(['bash', 'scripts/release/release-notes.sh', '1.2.3', $changelog]);
        $missing = releaseWorkflowRun(['bash', 'scripts/release/release-notes.sh', '9.9.9', $changelog]);
        $empty = releaseWorkflowRun(['bash', 'scripts/release/release-notes.sh', '1.2.1', $changelog]);
    } finally {
        unlink($changelog);
    }

    expect($notes->getExitCode())->toBe(0)
        ->and($notes->getOutput())->toContain('- Thing.')
        ->and($notes->getOutput())->not->toContain('Old.')
        ->and($notes->getOutput())->not->toContain('Next.')
        ->and($missing->getExitCode())->toBe(1)
        ->and($empty->getExitCode())->toBe(1);
});
