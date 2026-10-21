#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * The immutable BC baseline: a git tag, never the head or a regenerated artifact.
 *
 *   php scripts/release/baseline-ref.php [--head=<rev>] [--exclude=<tag>]
 *   php scripts/release/baseline-ref.php --package=<slug> [--head=<rev>] [--exclude=<tag>]
 *   php scripts/release/baseline-ref.php --self-test
 *
 * Package mode prints the highest reachable <slug>/v<semver> before HEAD, excluding tags at the release commit.
 * It prints `none` only when no package tags exist in a full clone; existing but unusable tags are an error.
 * Legacy mode prints one ref: the highest stable `v<major>.<minor>.<patch>` (major >= 1: the 0.x line predates the API promise and
 * is no baseline) reachable from --head (default HEAD), else the highest
 * `candidate/1.0.0-<N>`. --exclude leaves one tag out: the run of a tag push must not take the tag it qualifies as its own
 * baseline. Exit 2 with a message when no tag qualifies, 1 on a tool error. It reads no file and no
 * environment variable, and caches nothing; the repository is the current directory.
 */

/** @param list<string> $arguments */
function brGit(string $repo, array $arguments): string
{
    $command = 'git -C '.escapeshellarg($repo).' '.implode(' ', array_map('escapeshellarg', $arguments)).' 2>&1';
    exec($command, $lines, $code);

    if ($code !== 0) {
        throw new RuntimeException('git '.$arguments[0].' failed: '.trim(implode("\n", $lines)));
    }

    return implode("\n", $lines);
}

/** @return string|null the baseline tag, null when the head has none */
function brResolve(string $repo, string $head, ?string $exclude = null): ?string
{
    brGit($repo, ['rev-parse', '--verify', '--quiet', '--end-of-options', $head.'^{commit}']);
    $tags = array_values(array_filter(explode("\n", brGit($repo, ['tag', '--merged', $head]))));
    $stable = [];
    $candidates = [];

    foreach ($tags as $tag) {
        if ($tag === $exclude) {
            continue;
        }

        if (preg_match('/^v([1-9]\d*)\.(\d+)\.(\d+)$/D', $tag, $match)) {
            $stable[$tag] = [(int) $match[1], (int) $match[2], (int) $match[3]];
        } elseif (preg_match('/^candidate\/1\.0\.0-([1-9]\d*)$/D', $tag, $match)) {
            $candidates[$tag] = (int) $match[1];
        }
    }

    if ($stable !== []) {
        uasort($stable, static fn (array $a, array $b): int => $a <=> $b);

        return array_key_last($stable);
    }

    if ($candidates !== []) {
        asort($candidates);

        return array_key_last($candidates);
    }

    return null;
}

/** SemVer precedence, including arbitrary prerelease identifiers; build metadata has no precedence. */
function brCompareVersions(string $a, string $b): int
{
    $parts = static function (string $version): array {
        [$core, $pre] = array_pad(explode('-', explode('+', $version)[0], 2), 2, null);

        return [explode('.', $core), $pre === null ? null : explode('.', $pre)];
    };
    [$left, $leftPre] = $parts($a);
    [$right, $rightPre] = $parts($b);
    $numeric = static fn (string $x, string $y): int => (strlen($x) <=> strlen($y)) ?: strcmp($x, $y);

    foreach ($left as $index => $value) {
        if (($comparison = $numeric($value, $right[$index])) !== 0) {
            return $comparison;
        }
    }

    if ($leftPre === null || $rightPre === null) {
        return ($leftPre === null) <=> ($rightPre === null);
    }
    foreach ($leftPre as $index => $value) {
        if (! isset($rightPre[$index])) {
            return 1;
        }
        $other = $rightPre[$index];
        $comparison = match (true) {
            ctype_digit($value) && ctype_digit($other) => $numeric($value, $other),
            ctype_digit($value) => -1,
            ctype_digit($other) => 1,
            default => strcmp($value, $other),
        };

        if ($comparison !== 0) {
            return $comparison;
        }
    }

    return count($leftPre) <=> count($rightPre);
}

/** A package may prepare its first release only when it has no release tags at all. */
function brPackageResolve(string $repo, string $package, string $head, ?string $exclude = null): ?string
{
    if (preg_match('/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/D', $package) !== 1) {
        throw new RuntimeException('Invalid package slug');
    }
    $headSha = trim(brGit($repo, ['rev-parse', '--verify', '--end-of-options', $head.'^{commit}']));
    $all = array_values(array_filter(explode("\n", brGit($repo, ['tag', '--list', $package.'/v*']))));

    if ($all === []) {
        if (trim(brGit($repo, ['rev-parse', '--is-shallow-repository'])) === 'true') {
            throw new RuntimeException('No baseline in a shallow clone: fetch full history and tags');
        }

        return null;
    }
    $reachable = explode("\n", brGit($repo, ['tag', '--merged', $head]));
    $versions = [];

    $number = '(?:0|[1-9][0-9]*)';
    $identifier = '(?:'.$number.'|[0-9]*[A-Za-z-][0-9A-Za-z-]*)';

    foreach ($all as $tag) {
        if (! preg_match('#^'.preg_quote($package, '#').'/v'.$number.'\.'.$number.'\.'.$number.'(?:-'.$identifier.'(?:\.'.$identifier.')*)?(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?$#D', $tag)) {
            throw new RuntimeException('Invalid package release tag: '.$tag);
        }
        $sha = trim(brGit($repo, ['rev-parse', $tag.'^{commit}']));

        if ($tag !== $exclude && $sha !== $headSha && in_array($tag, $reachable, true)) {
            $versions[$tag] = substr($tag, strlen($package) + 2);
        }
    }

    if ($versions === []) {
        throw new RuntimeException('Package tags exist but no earlier reachable baseline for '.$package);
    }
    uasort($versions, brCompareVersions(...));

    return array_key_last($versions);
}

function brSelfTest(): int
{
    $repo = sys_get_temp_dir().'/chatom-baseline-ref-'.bin2hex(random_bytes(6));
    mkdir($repo, 0700);
    $failures = [];
    $expect = static function (string $label, mixed $actual, mixed $expected) use (&$failures): void {
        if ($actual !== $expected) {
            $failures[] = $label.': got '.json_encode($actual).', expected '.json_encode($expected);
        }
    };

    try {
        brGit($repo, ['init', '--quiet', '--initial-branch=main']);
        brGit($repo, ['config', 'user.name', 'baseline-ref self-test']);
        brGit($repo, ['config', 'user.email', 'self-test@localhost']);
        brGit($repo, ['config', 'commit.gpgsign', 'false']);
        brGit($repo, ['config', 'tag.gpgsign', 'false']);
        brGit($repo, ['config', 'core.hooksPath', '/dev/null']);
        $commit = static function (string $label) use ($repo): void {
            brGit($repo, ['commit', '--quiet', '--allow-empty', '-m', $label]);
        };
        $tag = static function (string $name) use ($repo): void {
            brGit($repo, ['tag', $name]);
        };

        $commit('c1');
        $expect('no tags', brResolve($repo, 'HEAD'), null);

        $tag('v0.5.0');
        $tag('not-a-release');
        $tag('candidate/1.0.0-rc');
        $commit('c2');
        $expect('the 0.x line is no baseline', brResolve($repo, 'HEAD'), null);
        $tag('v1.0.0-rc.0');
        $expect('a prerelease tag is no baseline', brResolve($repo, 'HEAD'), null);

        $tag('candidate/1.0.0-1');
        $commit('c3');
        $tag('candidate/1.0.0-2');
        $commit('c4');
        $tag('candidate/1.0.0-10');
        $expect('candidates compare numerically (10 > 2)', brResolve($repo, 'HEAD'), 'candidate/1.0.0-10');

        $commit('c5');
        $tag('v1.0.0-rc.1');
        $tag('v1.0.0');
        $expect('stable beats candidate', brResolve($repo, 'HEAD'), 'v1.0.0');
        $commit('c6');
        $tag('v1.0.10');
        $tag('v1.0.9');
        $expect('stable semver is numeric, a prerelease suffix never qualifies', brResolve($repo, 'HEAD'), 'v1.0.10');

        // A tag that is not reachable from the head is not a baseline.
        $commit('c7');
        brGit($repo, ['checkout', '--quiet', '-b', 'side', 'HEAD~1']);
        $commit('side');
        $tag('v9.9.9');
        brGit($repo, ['checkout', '--quiet', 'main']);
        $expect('the excluded tag is not a baseline', brResolve($repo, 'main', 'v1.0.10'), 'v1.0.9');
        $expect('excluding the only candidate leaves none', brResolve($repo, 'candidate/1.0.0-1', 'candidate/1.0.0-1'), null);
        $expect('unreachable tag is ignored', brResolve($repo, 'main'), 'v1.0.10');
        $expect('--head limits the search', brResolve($repo, 'v1.0.0'), 'v1.0.0');

        // A run through the command line: the ref on stdout, exit 2 for a head without a baseline.
        $run = static function (array $arguments) use ($repo): array {
            $process = proc_open([PHP_BINARY, __FILE__, ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $repo);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);

            return [proc_close($process), trim((string) $stdout), trim((string) $stderr)];
        };
        $expect('cli prints the ref', $run(['--head=main']), [0, 'v1.0.10', '']);
        brGit($repo, ['checkout', '--quiet', '--orphan', 'empty']);
        $commit('orphan');
        $result = $run(['--head=empty']);
        $expect('cli exit 2 without a baseline', [$result[0], $result[1]], [2, '']);

        if ($result[2] === '') {
            $failures[] = 'exit 2 must explain itself on stderr';
        }
        $result = $run(['--head=does-not-exist']);
        $expect('cli exit 1 on an unknown head', $result[0], 1);
    } catch (Throwable $error) {
        $failures[] = 'self-test error: '.$error->getMessage();
    } finally {
        if (str_starts_with($repo, sys_get_temp_dir().'/chatom-baseline-ref-') && is_dir($repo)) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
                $file->isDir() && ! $file->isLink() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
            }
            @rmdir($repo);
        }
    }

    if ($failures !== []) {
        fwrite(STDERR, "baseline-ref self-test FAILED:\n - ".implode("\n - ", $failures).PHP_EOL);

        return 1;
    }
    echo 'baseline-ref self-test: ok'.PHP_EOL;

    return 0;
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    try {
        $options = getopt('', ['package:', 'head:', 'exclude:', 'self-test']);

        if ($options === false) {
            throw new RuntimeException('Usage: baseline-ref.php [--head=<rev>] | --self-test');
        }

        if (isset($options['self-test'])) {
            exit(brSelfTest());
        }
        $head = $options['head'] ?? 'HEAD';

        if (! is_string($head) || $head === '' || str_starts_with($head, '-')) {
            throw new RuntimeException('--head must be a revision');
        }
        $exclude = $options['exclude'] ?? null;

        if ($exclude !== null && (! is_string($exclude) || $exclude === '')) {
            throw new RuntimeException('--exclude must be a tag name');
        }

        if (isset($options['package'])) {
            echo (brPackageResolve(getcwd() ?: '.', $options['package'], $head, $exclude) ?? 'none').PHP_EOL;
            exit(0);
        }
        $ref = brResolve(getcwd() ?: '.', $head, $exclude);

        if ($ref === null) {
            fwrite(STDERR, 'baseline-ref: no stable v<semver> or candidate/1.0.0-<N> tag is reachable from '.$head.PHP_EOL);
            exit(2);
        }
        echo $ref.PHP_EOL;
        exit(0);
    } catch (Throwable $error) {
        fwrite(STDERR, 'BASELINE_REF_ERROR: '.$error->getMessage().PHP_EOL);
        exit(1);
    }
}
