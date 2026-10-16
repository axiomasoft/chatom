#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * One version for the whole release: the tag without its `v` equals the release-version of composer.json and the
 * version of every manifest that carries one (packages/core/package.json, the path-repository versions of the root,
 * packages/core and packages/testkit composer.json).
 *
 *   php scripts/release/check-version.php v1.0.0
 *   php scripts/release/check-version.php --self-test
 *
 * Exit: 0 consistent, 1 a mismatch or an unreadable manifest, 2 usage.
 */

/** @return array<string, mixed> */
function cvJson(string $root, string $relative): array
{
    $content = @file_get_contents($root.'/'.$relative);

    if ($content === false) {
        throw new RuntimeException('Cannot read '.$relative);
    }
    $data = json_decode($content, true);

    if (! is_array($data)) {
        throw new RuntimeException($relative.' is not valid JSON');
    }

    return $data;
}

/** @return list<string> the mismatches, empty when the tag and every manifest agree */
function cvCheck(string $root, string $tag): array
{
    if (preg_match('/^v(\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?)$/D', $tag, $match) !== 1) {
        return ['the tag ['.$tag.'] is not v<semver>'];
    }
    $expected = $match[1];
    $problems = [];
    $check = static function (string $where, mixed $actual) use ($expected, &$problems): void {
        if ($actual !== $expected) {
            $problems[] = $where.' is '.json_encode($actual).', the tag says '.json_encode($expected);
        }
    };

    $root_composer = cvJson($root, 'composer.json');
    $check('composer.json extra.chatom.release-version', $root_composer['extra']['chatom']['release-version'] ?? null);
    $check('packages/core/package.json version', cvJson($root, 'packages/core/package.json')['version'] ?? null);

    foreach (['composer.json' => $root_composer, 'packages/core/composer.json' => null, 'packages/testkit/composer.json' => null] as $file => $manifest) {
        $manifest ??= cvJson($root, $file);

        foreach ($manifest['repositories'] ?? [] as $index => $repository) {
            foreach ($repository['options']['versions'] ?? [] as $package => $version) {
                $check($file.' repositories['.$index.'] version of '.$package, $version);
            }
        }
    }

    return $problems;
}

function cvWrite(string $path, array $data): void
{
    if (! is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }
    file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
}

function cvSelfTest(): int
{
    $root = sys_get_temp_dir().'/chatom-check-version-'.bin2hex(random_bytes(6));
    $failures = [];

    try {
        $versions = static fn (string $version, array $packages): array => [['type' => 'path', 'url' => '../*', 'options' => ['versions' => array_fill_keys($packages, $version)]]];
        $write = static function (string $version = '1.2.3') use ($root, $versions): void {
            cvWrite($root.'/composer.json', ['extra' => ['chatom' => ['release-version' => $version]], 'repositories' => $versions($version, ['axiomasoft/chatom', 'axiomasoft/chatom-testkit'])]);
            cvWrite($root.'/packages/core/package.json', ['name' => '@axiomasoft/chatom', 'version' => $version]);
            cvWrite($root.'/packages/core/composer.json', ['repositories' => $versions($version, ['axiomasoft/chatom', 'axiomasoft/chatom-testkit'])]);
            cvWrite($root.'/packages/testkit/composer.json', ['repositories' => $versions($version, ['axiomasoft/chatom', 'axiomasoft/chatom-testkit'])]);
        };
        $patch = static function (string $file, callable $change) use ($root): void {
            $data = cvJson($root, $file);
            $change($data);
            cvWrite($root.'/'.$file, $data);
        };
        $expect = static function (string $label, array $problems, string $fragment) use (&$failures): void {
            $joined = implode("\n", $problems);

            if ($fragment === '' ? $problems !== [] : ! str_contains($joined, $fragment)) {
                $failures[] = $label.': '.($joined === '' ? 'no problem reported' : $joined);
            }
        };

        $write();
        $expect('consistent', cvCheck($root, 'v1.2.3'), '');
        $expect('tag without v', cvCheck($root, '1.2.3'), 'is not v<semver>');
        $expect('tag with another version', cvCheck($root, 'v1.2.4'), 'release-version');
        $expect('a branch name', cvCheck($root, 'main'), 'is not v<semver>');

        $write('1.2.3-rc.1');
        $expect('prerelease tag', cvCheck($root, 'v1.2.3-rc.1'), '');

        $write();
        $patch('packages/core/package.json', static function (array &$d): void {
            $d['version'] = '1.2.2';
        });
        $expect('npm version', cvCheck($root, 'v1.2.3'), 'packages/core/package.json version');

        $write();
        $patch('packages/core/composer.json', static function (array &$d): void {
            $d['repositories'][0]['options']['versions']['axiomasoft/chatom-testkit'] = '1.2.2';
        });
        $expect('core path repository', cvCheck($root, 'v1.2.3'), 'packages/core/composer.json repositories[0] version of axiomasoft/chatom-testkit');

        $write();
        $patch('packages/testkit/composer.json', static function (array &$d): void {
            $d['repositories'][0]['options']['versions']['axiomasoft/chatom'] = '9.9.9';
        });
        $expect('testkit path repository', cvCheck($root, 'v1.2.3'), 'packages/testkit/composer.json');

        $write();
        $patch('composer.json', static function (array &$d): void {
            $d['repositories'][0]['options']['versions']['axiomasoft/chatom-full'] = '1.0.0-rc.1';
        });
        $expect('stale root entry', cvCheck($root, 'v1.2.3'), 'axiomasoft/chatom-full');

        $write();
        $patch('composer.json', static function (array &$d): void {
            unset($d['extra']['chatom']['release-version']);
        });
        $expect('missing release-version', cvCheck($root, 'v1.2.3'), 'release-version');

        unlink($root.'/packages/testkit/composer.json');

        try {
            cvCheck($root, 'v1.2.3');
            $failures[] = 'an unreadable manifest must fail';
        } catch (RuntimeException $error) {
            // expected: a missing manifest is a tool failure, never a pass
        }
    } catch (Throwable $error) {
        $failures[] = 'self-test error: '.$error->getMessage();
    } finally {
        if (str_starts_with($root, sys_get_temp_dir().'/chatom-check-version-') && is_dir($root)) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
                $file->isDir() && ! $file->isLink() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
            }
            @rmdir($root);
        }
    }

    if ($failures !== []) {
        fwrite(STDERR, "check-version self-test FAILED:\n - ".implode("\n - ", $failures).PHP_EOL);

        return 1;
    }
    echo 'check-version self-test: ok'.PHP_EOL;

    return 0;
}

try {
    $argument = $argv[1] ?? '';

    if ($argument === '--self-test') {
        exit(cvSelfTest());
    }

    if ($argument === '' || count($argv) !== 2) {
        fwrite(STDERR, 'usage: check-version.php <tag> | --self-test'.PHP_EOL);
        exit(2);
    }
    $problems = cvCheck(dirname(__DIR__, 2), $argument);

    foreach ($problems as $problem) {
        fwrite(STDERR, 'FAILED  '.$problem.PHP_EOL);
    }

    if ($problems !== []) {
        exit(1);
    }
    echo 'ok      '.$argument.' matches every manifest'.PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'CHECK_VERSION_ERROR: '.$error->getMessage().PHP_EOL);
    exit(1);
}
