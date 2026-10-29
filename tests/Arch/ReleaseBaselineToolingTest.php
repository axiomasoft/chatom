<?php

declare(strict_types=1);

use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Arch\Support\ReleasePackageIdentity;
use ChatomTooling\Quality\BcSnapshots;
use Symfony\Component\Filesystem\Filesystem;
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
    ConformanceProofControl::verify('tests/Arch/ReleaseBaselineToolingTest.php::passes the self-test of each baseline tool', 'release-baseline-selftest/v1', [
        'exit' => $process->getExitCode(),
        'marker_lines' => array_values(array_filter(explode("\n", $process->getOutput()), static fn (string $line): bool => str_contains($line, $marker))),
        'outcome' => $process->getExitCode() === 0 ? 'accepted' : 'rejected',
        'diagnostic' => $process->getExitCode() === 0 ? '' : $process->getErrorOutput(),
    ], $this->dataName() === '' ? null : $this->dataName());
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
    ConformanceProofControl::verify('tests/Arch/ReleaseBaselineToolingTest.php::maps the baseline gate G10 to the bc job', 'release-gate-map/v1', [
        'g10_jobs' => $map['gates']['G10']['jobs'],
        'g3_jobs' => $map['gates']['G3']['jobs'],
        'outcome' => in_array('ci:bc', $map['gates']['G10']['jobs'], true) ? 'accepted' : 'rejected',
        'diagnostic' => '',
    ], $this->dataName() === '' ? null : $this->dataName());
});

require_once BASELINE_TOOLING_ROOT.'/scripts/release/baseline-ref.php';
require_once BASELINE_TOOLING_ROOT.'/scripts/release/surface-diff.php';

it('records the initial core minimum as the candidate source baseline and not as a historical release', function (): void {
    require_once BASELINE_TOOLING_ROOT.'/scripts/package-source-hash.php';
    require_once BASELINE_TOOLING_ROOT.'/scripts/consumer-matrix-rows.php';
    $catalogue = json_decode((string) file_get_contents(BASELINE_TOOLING_ROOT.'/tests/Consumer/core-minimum-catalogue.json'), true, flags: JSON_THROW_ON_ERROR);
    $hash = chatomPackageSourceHash(BASELINE_TOOLING_ROOT.'/packages/core');
    $selected = consumerMinimumSelect($catalogue, ['^1.0', '1.0.0'], $hash, '1.0.0');

    expect($catalogue['historical_compatibility'])->toBeFalse()
        ->and($selected['kind'])->toBe('initial-source-baseline')
        ->and($selected['version'])->toBe('1.0.0')
        ->and($selected['claims_historical_release'])->toBeFalse()
        ->and($selected['package_sha256'])->toBe($hash)
        ->and($selected['source_ref'])->toBe('workspace:packages/core');
});

it('selects package tags by SemVer and never uses the release at HEAD', function (): void {
    $proofObservations = [];
    $repo = sys_get_temp_dir().'/chatom-package-baseline-'.bin2hex(random_bytes(6));
    mkdir($repo, 0700);
    $files = new Filesystem;

    try {
        brGit($repo, ['init', '--quiet', '--initial-branch=main']);
        brGit($repo, ['config', 'user.name', 'package baseline fixture']);
        brGit($repo, ['config', 'user.email', 'fixture@localhost']);
        brGit($repo, ['config', 'commit.gpgsign', 'false']);
        brGit($repo, ['config', 'tag.gpgsign', 'false']);
        brGit($repo, ['config', 'core.hooksPath', '/dev/null']);
        brGit($repo, ['commit', '--quiet', '--allow-empty', '-m', 'base']);
        expect($proofObservations['comments-without-tags'] = brPackageResolve($repo, 'comments', 'HEAD'))->toBeNull();

        foreach (['core/v1.0.9', 'core/v1.0.10', 'forum/v99.0.0', 'comments/v1.1.0-alpha.10', 'comments/v1.1.0-alpha.2'] as $tag) {
            brGit($repo, ['tag', $tag]);
        }
        expect(ConformanceProofControl::observeException(fn () => brPackageResolve($repo, 'core', 'HEAD'), $proofObservations, 'core-tag-at-head'))->toThrow(RuntimeException::class, 'tags exist');
        brGit($repo, ['commit', '--quiet', '--allow-empty', '-m', 'release']);
        brGit($repo, ['tag', 'core/v1.0.11']);
        expect($proofObservations['core-before-head-release'] = brPackageResolve($repo, 'core', 'HEAD'))->toBe('core/v1.0.10')
            ->and($proofObservations['comments-prerelease-order'] = brPackageResolve($repo, 'comments', 'HEAD'))->toBe('comments/v1.1.0-alpha.10')
            ->and($proofObservations['poll-without-tags'] = brPackageResolve($repo, 'poll', 'HEAD'))->toBeNull();
        brGit($repo, ['checkout', '--quiet', '-b', 'side']);
        brGit($repo, ['commit', '--quiet', '--allow-empty', '-m', 'unreachable']);
        brGit($repo, ['tag', 'poll/v1.0.0']);
        brGit($repo, ['checkout', '--quiet', 'main']);
        expect(ConformanceProofControl::observeException(fn () => brPackageResolve($repo, 'poll', 'HEAD'), $proofObservations, 'poll-unreachable-tag'))->toThrow(RuntimeException::class, 'tags exist');
    } finally {
        $files->remove($repo);
    }
    ConformanceProofControl::verify('tests/Arch/ReleaseBaselineToolingTest.php::selects package tags by SemVer and never uses the release at HEAD', 'release-package-baseline/v1', [...$proofObservations,
        'outcome' => $proofObservations['core-before-head-release'] === 'core/v1.0.10' ? 'accepted' : 'rejected',
        'diagnostic' => implode("\n", array_unique(array_column(array_filter([$proofObservations['core-tag-at-head'], $proofObservations['poll-unreachable-tag']], 'is_array'), 'message'))),
    ], $this->dataName() === '' ? null : $this->dataName());
});

it('bumps only the selected future package and leaves dry-run bytes untouched', function (): void {
    $proofObservations = [];
    $repo = sys_get_temp_dir().'/chatom-package-bump-'.bin2hex(random_bytes(6));
    $files = new Filesystem;
    $files->mkdir($repo.'/scripts/release');

    try {
        $files->copy(BASELINE_TOOLING_ROOT.'/scripts/bump-version.php', $repo.'/scripts/bump-version.php');
        $files->copy(BASELINE_TOOLING_ROOT.'/scripts/release/package-metadata.php', $repo.'/scripts/release/package-metadata.php');
        $versions = ['axiomasoft/chatom' => '1.0.0', 'axiomasoft/chatom-comments' => '1.0.0'];
        $repositories = [['type' => 'path', 'options' => ['versions' => $versions]]];
        $files->dumpFile($repo.'/composer.json', json_encode(['extra' => ['chatom' => ['packages' => ['core' => '1.0.0', 'comments' => '1.0.0']]], 'repositories' => $repositories]));

        foreach (['core', 'comments'] as $package) {
            $files->dumpFile($repo.'/packages/'.$package.'/composer.json', json_encode(['name' => 'axiomasoft/chatom'.($package === 'core' ? '' : '-comments'), 'repositories' => $repositories]));
            $files->dumpFile($repo.'/packages/'.$package.'/package.json', json_encode(['name' => '@fixture/'.$package, 'version' => '1.0.0']));
            $files->dumpFile($repo.'/packages/'.$package.'/CHANGELOG.md', "# Changelog\n\n## [1.0.0] - Unreleased\n");
        }
        $before = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo, FilesystemIterator::SKIP_DOTS)) as $file) {
            $before[$file->getPathname()] = hash_file('sha256', $file->getPathname());
        }
        $dry = new Process([PHP_BINARY, 'scripts/bump-version.php', '--package=comments', '--to=2.0.0-rc.1+build.2', '--dry-run'], $repo);
        $dry->run();
        expect($dry->getExitCode())->toBe(0, $dry->getErrorOutput())
            ->and($dry->getOutput())->toContain('packages/comments/CHANGELOG.md', 'packages/comments/package.json');
        $proofObservations['dry_run'] = ['exit' => $dry->getExitCode(), 'output' => str_replace($repo.'/', '', $dry->getOutput())];
        $proofObservations['dry_run_changed'] = [];

        foreach ($before as $path => $hash) {
            expect(hash_file('sha256', $path))->toBe($hash);

            if (hash_file('sha256', $path) !== $hash) {
                $proofObservations['dry_run_changed'][] = substr($path, strlen($repo) + 1);
            }
        }
        $apply = new Process([PHP_BINARY, 'scripts/bump-version.php', '--package=comments', '--to=2.0.0-rc.1+build.2'], $repo);
        $apply->run();
        expect($apply->getExitCode())->toBe(0, $apply->getErrorOutput());
        $root = releaseJson($repo.'/composer.json');
        expect($root['extra']['chatom']['packages'])->toBe(['core' => '1.0.0', 'comments' => '2.0.0-rc.1+build.2'])
            ->and(releaseJson($repo.'/packages/core/composer.json')['repositories'][0]['options']['versions'])->toBe(['axiomasoft/chatom' => '1.0.0', 'axiomasoft/chatom-comments' => '2.0.0-rc.1+build.2'])
            ->and(hash_file('sha256', $repo.'/packages/core/package.json'))->toBe($before[$repo.'/packages/core/package.json'])
            ->and(hash_file('sha256', $repo.'/packages/core/CHANGELOG.md'))->toBe($before[$repo.'/packages/core/CHANGELOG.md']);
        $proofObservations['apply'] = ['exit' => $apply->getExitCode(), 'root_packages' => $root['extra']['chatom']['packages'],
            'core_repository_versions' => releaseJson($repo.'/packages/core/composer.json')['repositories'][0]['options']['versions'],
            'core_npm_unchanged' => hash_file('sha256', $repo.'/packages/core/package.json') === $before[$repo.'/packages/core/package.json'],
            'core_changelog_unchanged' => hash_file('sha256', $repo.'/packages/core/CHANGELOG.md') === $before[$repo.'/packages/core/CHANGELOG.md']];
        $invalid = new Process([PHP_BINARY, 'scripts/bump-version.php', '--package=comments', '--to=1.0.0-01'], $repo);
        $invalid->run();
        expect($invalid->getExitCode())->toBe(1);
        $proofObservations['invalid'] = ['exit' => $invalid->getExitCode(), 'error' => str_replace($repo.'/', '', $invalid->getErrorOutput())];
    } finally {
        $files->remove($repo);
    }
    ConformanceProofControl::verify('tests/Arch/ReleaseBaselineToolingTest.php::bumps only the selected future package and leaves dry-run bytes untouched', 'release-bump-version/v1', [...$proofObservations,
        'outcome' => $proofObservations['apply']['exit'] === 0 ? 'accepted' : 'rejected',
        'diagnostic' => '',
    ], $this->dataName() === '' ? null : $this->dataName());
});

it('detects a real core PHP method removal despite a forum major bump', function (): void {
    require_once BASELINE_TOOLING_ROOT.'/scripts/quality/BcSnapshots.php';
    $directory = BcSnapshots::temporary();

    try {
        $report = new BcSnapshots(BASELINE_TOOLING_ROOT)->packageIsolationSelfTest($directory.'/report');
        expect($report['packages']['core']['exit'])->toBe(3)
            ->and($report['packages']['core']['comparison']['errors'])->not->toBeEmpty()
            ->and($report['packages']['core']['surfaces']['major'])->toBeFalse();
        $proofObservations = ['core_exit' => $report['packages']['core']['exit'],
            'core_errors' => $report['packages']['core']['comparison']['errors'],
            'core_major' => $report['packages']['core']['surfaces']['major']];
    } finally {
        BcSnapshots::remove($directory);
    }
    ConformanceProofControl::verify('tests/Arch/ReleaseBaselineToolingTest.php::detects a real core PHP method removal despite a forum major bump', 'release-bc-snapshots/v1', [...$proofObservations,
        'outcome' => $proofObservations['core_errors'] === [] ? 'accepted' : 'rejected',
        'diagnostic' => json_encode($proofObservations['core_errors'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
    ], $this->dataName() === '' ? null : $this->dataName());
});

it('attributes shared identities to their owning packages under independent versions', function (): void {
    $repo = sys_get_temp_dir().'/chatom-package-surfaces-'.bin2hex(random_bytes(6));
    $files = new Filesystem;
    $files->mkdir($repo);

    try {
        foreach (glob(BASELINE_TOOLING_ROOT.'/packages/*/composer.json') as $manifest) {
            $slug = basename(dirname($manifest));
            $files->copy($manifest, $repo.'/packages/'.$slug.'/composer.json');
            foreach (glob(dirname($manifest).'/config/*.php') as $config) {
                $files->copy($config, $repo.'/packages/'.$slug.'/config/'.basename($config));
            }
            $nodes = dirname($manifest).'/resources/contracts/nodes.json';

            if (is_file($nodes)) {
                $files->copy($nodes, $repo.'/packages/'.$slug.'/resources/contracts/nodes.json');
            }
        }
        $files->dumpFile($repo.'/packages/comments/composer.json', json_encode(['extra' => ['chatom' => ['owns' => ['routes' => ['chatom.comments.*']]]]]));
        $files->mirror(BASELINE_TOOLING_ROOT.'/tests/Fixtures/Identities', $repo.'/tests/Fixtures/Identities');
        $routes = releaseJson($repo.'/tests/Fixtures/Identities/routes.json');
        $routes['vocabularies']['routes']['frozen']['chatom.comments.index'] = 'GET comments';
        $files->dumpFile($repo.'/tests/Fixtures/Identities/routes.json', json_encode($routes));
        $files->dumpFile($repo.'/composer.json', json_encode(['extra' => ['chatom' => ['packages' => ['core' => '1.0.0', 'forum' => '1.0.0', 'comments' => '1.0.0']]]]));
        brGit($repo, ['init', '--quiet', '--initial-branch=main']);
        brGit($repo, ['config', 'user.name', 'package surfaces fixture']);
        brGit($repo, ['config', 'user.email', 'fixture@localhost']);
        brGit($repo, ['config', 'commit.gpgsign', 'false']);
        brGit($repo, ['config', 'tag.gpgsign', 'false']);
        brGit($repo, ['config', 'core.hooksPath', '/dev/null']);
        brGit($repo, ['add', '.']);
        brGit($repo, ['commit', '--quiet', '-m', 'baseline']);
        foreach (['core', 'forum', 'comments'] as $slug) {
            brGit($repo, ['tag', $slug.'/v1.0.0']);
        }
        $files->dumpFile($repo.'/composer.json', json_encode(['extra' => ['chatom' => ['packages' => ['core' => '1.0.1', 'forum' => '2.0.0', 'comments' => '1.0.1']]]]));

        foreach ([
            ['routes', 'routes', 'chatom.forum.topics.index', 'forum'],
            ['routes', 'routes', 'chatom.channels.index', 'core'],
            ['routes', 'routes', 'chatom.comments.index', 'comments'],
            ['commands', 'commands', 'chatom:forum:rerank', 'forum'],
            ['config', 'keys', 'chatom-forum.connection', 'forum'],
            ['config', 'env', 'CHATOM_WEBHOOK_TIMEOUT', 'webhooks'],
            ['events', 'wire_keys', 'message.created', 'core'],
            ['events', 'webhook_events', 'message.created', 'webhooks'],
            ['errors', 'module_codes', 'forum.space_misconfigured', 'forum'],
            ['errors', 'core_codes', 'not_found', 'core'],
            ['npm', 'exports', '@axiomasoft/chatom-testkit .', 'testkit'],
            ['resources', 'plugin_ids', 'chatom.forum', 'forum'],
            ['resources', 'schema_components', 'forum', 'forum'],
            ['resources', 'node_slugs', 'chatom.voice-message', 'voice-message'],
            ['persisted', 'values', 'attachments.state', 'attachments'],
            ['persisted', 'values', 'forum.subscriptions.level', 'forum'],
        ] as [$section, $vocabulary, $identity, $owner]) {
            $path = $repo.'/tests/Fixtures/Identities/'.$section.'.json';
            $original = (string) file_get_contents($path);
            $data = json_decode($original, true, flags: JSON_THROW_ON_ERROR);
            $frozen = &$data['vocabularies'][$vocabulary]['frozen'];

            if (array_is_list($frozen)) {
                expect($frozen)->toContain($identity);
                $frozen = array_values(array_diff($frozen, [$identity]));
            } else {
                expect($frozen)->toHaveKey($identity);
                unset($frozen[$identity]);
            }
            unset($frozen);
            $files->dumpFile($path, json_encode($data));

            foreach (['core', $owner] as $selected) {
                $before = sdCollect($repo, 'core/v1.0.0', $selected);
                $after = sdCollect($repo, 'worktree', $selected);
                $report = sdCompare($before, $after);
                expect($report->breaking !== [])->toBe($selected === $owner, $section.'/'.$vocabulary.'/'.$identity.' selected='.$selected);
            }

            if (in_array($owner, ['core', 'forum', 'comments'], true)) {
                $report = sdRun($repo, $owner.'/v1.0.0', 'worktree', $owner);
                expect($report['major'])->toBe($owner === 'forum')
                    ->and($report['breaking'])->not->toBeEmpty();
            }
            $files->dumpFile($path, $original);
        }
    } finally {
        $files->remove($repo);
    }
});

it('checks tags and builds Composer archives with each package version after a poll patch', function (): void {
    $proofObservations = [];
    $repo = sys_get_temp_dir().'/chatom-package-artifacts-'.bin2hex(random_bytes(6));
    $files = new Filesystem;
    $files->mkdir($repo.'/scripts/release');

    try {
        foreach (['release/check-version.php', 'release/build-archives.sh', 'release/package-metadata.php', 'bump-version.php', 'consumer-archive.sh'] as $script) {
            $files->copy(BASELINE_TOOLING_ROOT.'/scripts/'.$script, $repo.'/scripts/'.$script);
        }
        $versions = ['core' => '1.4.0', 'forum' => '2.0.0', 'poll' => '1.0.0'];
        $names = ['core' => 'axiomasoft/chatom', 'forum' => 'axiomasoft/chatom-forum', 'poll' => 'axiomasoft/chatom-poll'];
        $repositories = [['type' => 'path', 'url' => 'packages/*', 'options' => ['versions' => array_combine(array_values($names), array_values($versions))]]];
        $files->dumpFile($repo.'/composer.json', json_encode(['extra' => ['chatom' => ['packages' => $versions]], 'repositories' => $repositories]));

        foreach ($versions as $slug => $version) {
            $files->dumpFile($repo.'/packages/'.$slug.'/composer.json', json_encode(['name' => $names[$slug], 'description' => 'Archive fixture', 'license' => 'MIT', 'repositories' => $repositories]));
            $files->dumpFile($repo.'/packages/'.$slug.'/package.json', json_encode(['name' => '@fixture/'.$slug, 'version' => $version]));
            $files->dumpFile($repo.'/packages/'.$slug.'/CHANGELOG.md', "# Changelog\n\n## [".$version."] - Unreleased\n");
        }
        brGit($repo, ['init', '--quiet', '--initial-branch=main']);
        brGit($repo, ['add', '.']);
        $bump = new Process([PHP_BINARY, 'scripts/bump-version.php', '--package=poll', '--to=1.0.1'], $repo);
        $bump->mustRun();
        $versions['poll'] = '1.0.1';
        expect(releaseJson($repo.'/composer.json')['extra']['chatom']['packages'])->toBe($versions);
        $proofObservations['bumped_packages'] = releaseJson($repo.'/composer.json')['extra']['chatom']['packages'];

        foreach ($versions as $slug => $version) {
            $check = new Process([PHP_BINARY, 'scripts/release/check-version.php', $slug.'/v'.$version], $repo);
            $check->mustRun();
            $proofObservations['check_'.$slug] = ['exit' => $check->getExitCode(), 'error' => str_replace($repo.'/', '', $check->getErrorOutput())];
        }
        $source = (string) file_get_contents(BASELINE_TOOLING_ROOT.'/scripts/test-consumer-install.sh');
        expect(preg_match('/^profile_requirements\(\) \{.*?^\}/ms', $source, $function))->toBe(1);
        $files->dumpFile($repo.'/profiles/independent/composer.json', json_encode(['require' => array_fill_keys(array_values($names), '@release-version')]));
        $requirements = new Process(['bash', '-c', $function[0]."\nROOT=".escapeshellarg($repo)."\nPROJECTS=".escapeshellarg($repo.'/profiles')."\nPACKAGE_VERSION=1.4.0\nprofile_requirements independent"], $repo);
        $requirements->mustRun();
        expect($requirements->getOutput())->toBe("axiomasoft/chatom:1.4.0\naxiomasoft/chatom-forum:2.0.0\naxiomasoft/chatom-poll:1.0.1\n");
        $proofObservations['requirements'] = $requirements->getOutput();
        $archive = new Process(['bash', 'scripts/release/build-archives.sh', $repo.'/archives', '--composer-only'], $repo, timeout: 120);
        $archive->mustRun();
        expect(glob($repo.'/archives/*.zip'))->toHaveCount(3);
        $proofObservations['archives'] = array_map('basename', glob($repo.'/archives/*.zip'));
        foreach ($versions as $slug => $version) {
            $basename = str_replace('/', '-', $names[$slug]).'-'.$version.'.zip';
            $zip = new ZipArchive;
            expect($zip->open($repo.'/archives/'.$basename))->toBeTrue();
            $manifest = json_decode($zip->getFromName('composer.json'), true, flags: JSON_THROW_ON_ERROR);
            $zip->close();
            expect($manifest['name'])->toBe($names[$slug])->and($manifest['version'])->toBe($version);
            $proofObservations['manifest_'.$slug] = ['name' => $manifest['name'], 'version' => $manifest['version']];
        }
        $npm = releaseJson($repo.'/packages/forum/package.json');
        $npm['version'] = '1.0.0';
        $files->dumpFile($repo.'/packages/forum/package.json', json_encode($npm));
        $badNpm = new Process([PHP_BINARY, 'scripts/release/check-version.php', 'forum/v2.0.0'], $repo);
        $badNpm->run();
        expect($badNpm->getExitCode())->toBe(1)
            ->and($badNpm->getErrorOutput())->toContain('packages/forum/package.json version');
        $proofObservations['bad_npm'] = ['exit' => $badNpm->getExitCode(), 'error' => str_replace($repo.'/', '', $badNpm->getErrorOutput())];
        $manifest = releaseJson($repo.'/packages/forum/composer.json');
        $manifest['repositories'][0]['options']['versions'][$names['poll']] = '1.0.0';
        $files->dumpFile($repo.'/packages/forum/composer.json', json_encode($manifest));
        $badRepository = new Process([PHP_BINARY, 'scripts/release/check-version.php', 'poll/v1.0.1'], $repo);
        $badRepository->run();
        expect($badRepository->getExitCode())->toBe(1)
            ->and($badRepository->getErrorOutput())->toContain('packages/forum/composer.json repositories[0] version of axiomasoft/chatom-poll');
        $proofObservations['bad_repository'] = ['exit' => $badRepository->getExitCode(), 'error' => str_replace($repo.'/', '', $badRepository->getErrorOutput())];
    } finally {
        $files->remove($repo);
    }
    ConformanceProofControl::verify('tests/Arch/ReleaseBaselineToolingTest.php::checks tags and builds Composer archives with each package version after a poll patch', 'release-artifacts/v1', [...$proofObservations,
        'outcome' => ($proofObservations['check_core']['exit'] + $proofObservations['check_forum']['exit'] + $proofObservations['check_poll']['exit']) === 0 ? 'accepted' : 'rejected',
        'diagnostic' => '',
    ], $this->dataName() === '' ? null : $this->dataName());
});

it('accepts independent package versions, tags, splits, changelogs and archives', function (): void {
    $root = BASELINE_TOOLING_ROOT;
    $matching = ReleasePackageIdentity::problems($root, [
        'archives' => ['forum' => ['name' => 'axiomasoft/chatom-forum', 'version' => '1.0.0']],
    ]);

    $proofObservations = [];
    expect(ConformanceProofControl::observeFindings($matching, $proofObservations, 'matching-identity'))->toBe([])
        ->and(is_file($root.'/split.json'))->toBeTrue()
        ->and(is_file($root.'/packages/forum/CHANGELOG.md'))->toBeTrue();
    ConformanceProofControl::verifyFindings('tests/Arch/ReleaseBaselineToolingTest.php::accepts independent package versions, tags, splits, changelogs and archives', 'release-package-identity/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

it('rejects a broken forum split identity', function (): void {
    $problems = ReleasePackageIdentity::problems(BASELINE_TOOLING_ROOT, [
        'split' => ['packages/forum' => ['repo' => 'axiomasoft/wrong', 'name' => 'axiomasoft/wrong']],
    ]);

    expect($problems)->toContain('packages/forum split identity does not match the package slug')
        ->and($problems)->toContain('packages/forum composer name does not match split.json');
    ConformanceProofControl::verifyFindings('tests/Arch/ReleaseBaselineToolingTest.php::rejects a broken forum split identity', 'release-package-identity/v1', ['overlay' => $problems], $this->dataName() === '' ? null : $this->dataName());
});

it('rejects a forum changelog that does not contain its package version', function (): void {
    $problems = ReleasePackageIdentity::problems(BASELINE_TOOLING_ROOT, [
        'changelogs' => ['forum' => "# Changelog\n\n## [9.9.9] - Unreleased\n"],
    ]);

    expect($problems)->toContain('forum changelog has no section for 1.0.0');
    ConformanceProofControl::verifyFindings('tests/Arch/ReleaseBaselineToolingTest.php::rejects a forum changelog that does not contain its package version', 'release-package-identity/v1', ['overlay' => $problems], $this->dataName() === '' ? null : $this->dataName());
});

it('rejects an invalid independent package version', function (): void {
    $problems = ReleasePackageIdentity::problems(BASELINE_TOOLING_ROOT, [
        'versions' => ['forum' => '1.0.0-01'],
    ]);

    expect($problems)->toContain('forum version is not an independent SemVer');
    ConformanceProofControl::verifyFindings('tests/Arch/ReleaseBaselineToolingTest.php::rejects an invalid independent package version', 'release-package-identity/v1', ['overlay' => $problems], $this->dataName() === '' ? null : $this->dataName());
});

it('rejects an archive whose manifest version is not the package version', function (): void {
    $problems = ReleasePackageIdentity::problems(BASELINE_TOOLING_ROOT, [
        'archives' => ['forum' => ['name' => 'axiomasoft/chatom-forum', 'version' => '9.9.9']],
    ]);

    expect($problems)->toContain('forum archive manifest does not match the package version');
    ConformanceProofControl::verifyFindings('tests/Arch/ReleaseBaselineToolingTest.php::rejects an archive whose manifest version is not the package version', 'release-package-identity/v1', ['overlay' => $problems], $this->dataName() === '' ? null : $this->dataName());
});

it('rejects a package tag that is not an ancestor of HEAD', function (): void {
    $proofObservations = [];
    $repo = sys_get_temp_dir().'/chatom-package-tag-'.bin2hex(random_bytes(4));
    $files = new Filesystem;
    mkdir($repo, 0700);

    try {
        brGit($repo, ['init', '--quiet', '--initial-branch=main']);
        brGit($repo, ['config', 'user.name', 'package tag fixture']);
        brGit($repo, ['config', 'user.email', 'fixture@localhost']);
        brGit($repo, ['config', 'commit.gpgsign', 'false']);
        brGit($repo, ['config', 'tag.gpgsign', 'false']);
        brGit($repo, ['config', 'core.hooksPath', '/dev/null']);
        brGit($repo, ['commit', '--quiet', '--allow-empty', '-m', 'base']);
        brGit($repo, ['checkout', '--quiet', '-b', 'side']);
        brGit($repo, ['commit', '--quiet', '--allow-empty', '-m', 'side']);
        brGit($repo, ['tag', 'forum/v1.0.0']);
        brGit($repo, ['checkout', '--quiet', 'main']);

        expect(ConformanceProofControl::observeException(fn () => brPackageResolve($repo, 'forum', 'HEAD'), $proofObservations, 'attempt-1'))
            ->toThrow(RuntimeException::class, 'Package tags exist but no earlier reachable baseline');
    } finally {
        $files->remove($repo);
    }
    ConformanceProofControl::verifyExceptions('tests/Arch/ReleaseBaselineToolingTest.php::rejects a package tag that is not an ancestor of HEAD', 'owning-detector-exceptions/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});
