#!/usr/bin/env php
<?php

declare(strict_types=1);

/** Checks one package release tag against its version metadata and local manifests. */
require_once __DIR__.'/package-metadata.php';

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
    if (preg_match('#^([a-z][a-z0-9-]*)/v(.+)$#D', $tag, $match) !== 1) {
        return ['the tag ['.$tag.'] is not <slug>/v<semver>'];
    }
    [$package, $expected] = [$match[1], $match[2]];
    releaseSlug($package);
    releaseSemver($expected);
    $problems = [];
    $check = static function (string $where, mixed $actual) use ($expected, &$problems): void {
        if ($actual !== $expected) {
            $problems[] = $where.' is '.json_encode($actual).', the tag says '.json_encode($expected);
        }
    };
    $rootComposer = cvJson($root, 'composer.json');
    $check('composer.json extra.chatom.packages.'.$package, $rootComposer['extra']['chatom']['packages'][$package] ?? null);
    $owner = cvJson($root, 'packages/'.$package.'/composer.json');
    $npm = 'packages/'.$package.'/package.json';

    if (is_file($root.'/'.$npm)) {
        $check($npm.' version', cvJson($root, $npm)['version'] ?? null);
    }
    $files = ['composer.json', ...array_map(static fn (string $path): string => substr($path, strlen($root) + 1), glob($root.'/packages/*/composer.json') ?: [])];
    foreach (array_keys($rootComposer['extra']['chatom']['packages'] ?? []) as $slug) {
        releaseSlug($slug);
        $files[] = 'packages/'.$slug.'/composer.json';
    }
    foreach (array_unique($files) as $file) {
        foreach (cvJson($root, $file)['repositories'] ?? [] as $index => $repository) {
            if (($repository['type'] ?? null) === 'path' && array_key_exists($owner['name'], $repository['options']['versions'] ?? [])) {
                $check($file.' repositories['.$index.'] version of '.$owner['name'], $repository['options']['versions'][$owner['name']]);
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
            cvWrite($root.'/composer.json', ['extra' => ['chatom' => ['packages' => ['core' => $version, 'testkit' => $version]]], 'repositories' => $versions($version, ['axiomasoft/chatom', 'axiomasoft/chatom-testkit'])]);
            cvWrite($root.'/packages/core/package.json', ['name' => '@axiomasoft/chatom', 'version' => $version]);
            cvWrite($root.'/packages/core/composer.json', ['name' => 'axiomasoft/chatom', 'repositories' => $versions($version, ['axiomasoft/chatom', 'axiomasoft/chatom-testkit'])]);
            cvWrite($root.'/packages/testkit/composer.json', ['name' => 'axiomasoft/chatom-testkit', 'repositories' => $versions($version, ['axiomasoft/chatom', 'axiomasoft/chatom-testkit'])]);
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
        $expect('consistent', cvCheck($root, 'core/v1.2.3'), '');
        $expect('tag without v', cvCheck($root, '1.2.3'), 'is not <slug>/v<semver>');
        $expect('tag with another version', cvCheck($root, 'core/v1.2.4'), 'packages.core');
        $expect('a branch name', cvCheck($root, 'main'), 'is not <slug>/v<semver>');

        $write('1.2.3-rc.1');
        $expect('prerelease tag', cvCheck($root, 'core/v1.2.3-rc.1'), '');

        $write();
        $patch('packages/core/package.json', static function (array &$d): void {
            $d['version'] = '1.2.2';
        });
        $expect('npm version', cvCheck($root, 'core/v1.2.3'), 'packages/core/package.json version');

        $write();
        $patch('packages/core/composer.json', static function (array &$d): void {
            $d['repositories'][0]['options']['versions']['axiomasoft/chatom'] = '1.2.2';
        });
        $expect('core path repository', cvCheck($root, 'core/v1.2.3'), 'packages/core/composer.json repositories[0] version of axiomasoft/chatom');

        $write();
        $patch('packages/testkit/composer.json', static function (array &$d): void {
            $d['repositories'][0]['options']['versions']['axiomasoft/chatom'] = '9.9.9';
        });
        $expect('testkit path repository', cvCheck($root, 'core/v1.2.3'), 'packages/testkit/composer.json');

        $write();
        $patch('composer.json', static function (array &$d): void {
            $d['repositories'][0]['options']['versions']['axiomasoft/chatom-full'] = '1.0.0-rc.1';
        });
        $expect('independent root entry', cvCheck($root, 'core/v1.2.3'), '');

        $write();
        $patch('composer.json', static function (array &$d): void {
            unset($d['extra']['chatom']['packages']['core']);
        });
        $expect('missing package version', cvCheck($root, 'core/v1.2.3'), 'packages.core');

        unlink($root.'/packages/testkit/composer.json');

        try {
            cvCheck($root, 'core/v1.2.3');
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
