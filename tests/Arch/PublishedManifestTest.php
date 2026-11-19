<?php

declare(strict_types=1);

/** @return list<string> */
function publishedManifestViolations(array $manifest, string $slug): array
{
    $errors = [];

    $requiresPackmanPreRelease = false;

    foreach (['require', 'require-dev'] as $section) {
        foreach ($manifest[$section] ?? [] as $package => $constraint) {
            if (str_starts_with($package, 'axiomasoft/packman')) {
                $minimum = $package === 'axiomasoft/packman-plugins' && $slug !== 'testkit' ? '^0.1.1' : '^0.1';
                if ($constraint !== $minimum) {
                    $errors[] = "{$section}.{$package} must be {$minimum}; got {$constraint}";
                }
                $requiresPackmanPreRelease = true;

                continue;
            }

            if (str_starts_with($package, 'axiomasoft/') && $constraint !== '^1.0') {
                $errors[] = "{$section}.{$package} must be ^1.0; got {$constraint}";
            }
        }
    }

    if (! $requiresPackmanPreRelease) {
        foreach (['minimum-stability', 'prefer-stable'] as $key) {
            if (array_key_exists($key, $manifest)) {
                $errors[] = "{$key} must be absent";
            }
        }
    } else {
        if (array_key_exists('minimum-stability', $manifest) && $manifest['minimum-stability'] !== 'dev') {
            $errors[] = 'minimum-stability must be dev when pre-1.0 Packman is required';
        }

        if (array_key_exists('prefer-stable', $manifest) && $manifest['prefer-stable'] !== true) {
            $errors[] = 'prefer-stable must be true when pre-1.0 Packman is required';
        }
    }

    if ($slug !== 'core' && isset($manifest['require']['laravel/framework'])) {
        $errors[] = 'only core may require laravel/framework';
    }

    if (array_key_exists('repositories', $manifest)) {
        $repositories = $manifest['repositories'];

        if (! is_array($repositories) || $repositories === [] || ! array_is_list($repositories)) {
            $errors[] = 'repositories must be one ../* path repository with symlink and stable versions';
        } else {
            $allVersions = [];
            $seenChatomRepo = false;

            foreach ($repositories as $repository) {
                if (! is_array($repository) || array_diff(array_keys($repository), ['type', 'url', 'options']) !== []
                    || ($repository['type'] ?? null) !== 'path') {
                    $errors[] = 'repositories must be one ../* path repository with symlink and stable versions';

                    continue;
                }

                $url = $repository['url'] ?? null;
                $options = $repository['options'] ?? [];
                $versions = $options['versions'] ?? null;

                if (($options['symlink'] ?? null) !== true
                    || array_diff(array_keys($options), ['symlink', 'versions']) !== []
                    || ! is_array($versions) || $versions === []) {
                    $errors[] = 'repositories must be one ../* path repository with symlink and stable versions';

                    continue;
                }

                if ($url === '../../../packman/packages/*') {
                    foreach ($versions as $package => $version) {
                        if (! str_starts_with($package, 'axiomasoft/packman') || ! is_string($version)
                            || preg_match('/^\d+\.\d+\.\d+$/D', $version) !== 1) {
                            $errors[] = "repositories version for {$package} must be a stable release";
                        }
                        $allVersions[$package] = $version;
                    }
                } elseif ($url === '../*') {
                    $seenChatomRepo = true;

                    foreach ($versions as $package => $version) {
                        if (! str_starts_with($package, 'axiomasoft/chatom') || ! is_string($version)
                            || preg_match('/^\d+\.\d+\.\d+$/D', $version) !== 1) {
                            $errors[] = "repositories version for {$package} must be a stable release";
                        }
                        $allVersions[$package] = $version;
                    }
                } else {
                    $errors[] = 'repositories must be one ../* path repository with symlink and stable versions';
                }
            }

            if (! $seenChatomRepo) {
                $errors[] = 'repositories must include ../* path repository';
            }

            foreach (['require', 'require-dev'] as $section) {
                foreach (array_keys($manifest[$section] ?? []) as $package) {
                    if (str_starts_with($package, 'axiomasoft/') && ! array_key_exists($package, $allVersions)) {
                        $errors[] = "repositories versions missing {$package}";
                    }
                }
            }
        }
    }

    return $errors;
}

dataset('published Composer manifests', function (): iterable {
    foreach (glob(dirname(__DIR__, 2).'/packages/*/composer.json') ?: [] as $path) {
        yield basename(dirname($path)) => [$path];
    }
});

test('published manifests use stable independent package requirements', function (string $path): void {
    $manifest = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

    expect(publishedManifestViolations($manifest, basename(dirname($path))))->toBe([]);
})->with('published Composer manifests');

test('published packages declare Packman taxonomy and ship every contract artifact', function (string $path): void {
    $manifest = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    $root = dirname(__DIR__, 2);
    $packman = json_decode((string) file_get_contents($root.'/packman.json'), true, flags: JSON_THROW_ON_ERROR);
    $packages = array_column($packman['packages'], null, 'name');
    $package = $packages[$manifest['name']];
    $taxonomy = $manifest['extra']['packman'];

    expect($taxonomy['schema-version'])->toBe(1)
        ->and($taxonomy['package-type'])->toBe($package['type'])
        ->and($taxonomy['stability'])->toBe('stable')
        ->and($taxonomy['owns'])->toBe($package['owns']);

    foreach (['README.md', 'CHANGELOG.md', 'resources/contracts/php-api.json', 'resources/contracts/error-codes.json', 'resources/schemas/config.schema.json'] as $artifact) {
        expect(is_file(dirname($path).'/'.$artifact))->toBeTrue($manifest['name'].' is missing '.$artifact);
    }
})->with('published Composer manifests');

test('published manifests reject development requirements and repository overrides', function (array $override): void {
    $manifest = ['require' => ['axiomasoft/chatom' => '^1.0']];

    expect(publishedManifestViolations(array_replace($manifest, $override), 'forum'))->not->toBe([]);
})->with([
    'self.version' => [['require' => ['axiomasoft/chatom' => 'self.version']]],
    '@dev' => [['require-dev' => ['axiomasoft/chatom-testkit' => '^1.0@dev']]],
    'dev branch' => [['require' => ['axiomasoft/chatom' => 'dev-main']]],
    'another minor' => [['require' => ['axiomasoft/chatom' => '^1.1']]],
    'minimum stability' => [['minimum-stability' => 'stable']],
    'prefer stable' => [['prefer-stable' => false]],
    'framework dependency' => [['require' => ['laravel/framework' => '^13.0']]],
    'empty repositories' => [['repositories' => []]],
    'foreign repository' => [['repositories' => [['type' => 'vcs', 'url' => 'https://example.com']]]],
    'missing versions' => [['repositories' => [['type' => 'path', 'url' => '../*', 'options' => ['symlink' => true]]]]],
    'development version' => [['repositories' => [['type' => 'path', 'url' => '../*', 'options' => ['symlink' => true, 'versions' => ['axiomasoft/chatom' => 'dev-main']]]]]],
    'packman development version' => [['repositories' => [['type' => 'path', 'url' => '../../../packman/packages/*', 'options' => ['symlink' => true, 'versions' => ['axiomasoft/packman' => '0.1.x-dev']]]]]],
    'extra repository option' => [['repositories' => [['type' => 'path', 'url' => '../*', 'options' => ['symlink' => true, 'reference' => 'none', 'versions' => ['axiomasoft/chatom' => '1.0.0']]]]]],
    'missing dependency version' => [['repositories' => [['type' => 'path', 'url' => '../*', 'options' => ['symlink' => true, 'versions' => ['axiomasoft/chatom-testkit' => '1.0.0']]]]]],
]);

test('published packages exclude development artifacts from Git archives', function (string $path): void {
    $attributes = (string) file_get_contents(dirname($path).'/.gitattributes');

    foreach (['tests', 'js', 'node_modules', 'phpunit.xml', 'testbench.yaml', 'infection.json5', 'composer-dependency-analyser.php', '.phpunit.cache'] as $entry) {
        expect($attributes)->toMatch('/^\/'.preg_quote($entry, '/').'\s+export-ignore\s*$/m');
    }
})->with('published Composer manifests');
