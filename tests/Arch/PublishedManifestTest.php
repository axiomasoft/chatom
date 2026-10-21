<?php

declare(strict_types=1);

/** @return list<string> */
function publishedManifestViolations(array $manifest, string $slug): array
{
    $errors = [];

    foreach (['minimum-stability', 'prefer-stable'] as $key) {
        if (array_key_exists($key, $manifest)) {
            $errors[] = "{$key} must be absent";
        }
    }

    foreach (['require', 'require-dev'] as $section) {
        foreach ($manifest[$section] ?? [] as $package => $constraint) {
            if (str_starts_with($package, 'axiomasoft/') && $constraint !== '^1.0') {
                $errors[] = "{$section}.{$package} must be ^1.0; got {$constraint}";
            }
        }
    }

    if ($slug !== 'core' && isset($manifest['require']['laravel/framework'])) {
        $errors[] = 'only core may require laravel/framework';
    }

    if (array_key_exists('repositories', $manifest)) {
        $repositories = $manifest['repositories'];
        $repository = is_array($repositories) ? ($repositories[0] ?? []) : [];
        $options = $repository['options'] ?? [];
        $versions = $options['versions'] ?? null;

        if (! is_array($repositories) || array_keys($repositories) !== [0]
            || array_diff(array_keys($repository), ['type', 'url', 'options']) !== []
            || ($repository['type'] ?? null) !== 'path' || ($repository['url'] ?? null) !== '../*'
            || ($options['symlink'] ?? null) !== true
            || array_diff(array_keys($options), ['symlink', 'versions']) !== []
            || ! is_array($versions) || $versions === []) {
            $errors[] = 'repositories must be one ../* path repository with symlink and stable versions';
        } else {
            foreach ($versions as $package => $version) {
                if (! str_starts_with($package, 'axiomasoft/') || ! is_string($version)
                    || preg_match('/^\d+\.\d+\.\d+$/D', $version) !== 1) {
                    $errors[] = "repositories version for {$package} must be a stable release";
                }
            }

            foreach (['require', 'require-dev'] as $section) {
                foreach (array_keys($manifest[$section] ?? []) as $package) {
                    if (str_starts_with($package, 'axiomasoft/') && ! array_key_exists($package, $versions)) {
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
    'extra repository option' => [['repositories' => [['type' => 'path', 'url' => '../*', 'options' => ['symlink' => true, 'reference' => 'none', 'versions' => ['axiomasoft/chatom' => '1.0.0']]]]]],
    'missing dependency version' => [['repositories' => [['type' => 'path', 'url' => '../*', 'options' => ['symlink' => true, 'versions' => ['axiomasoft/chatom-testkit' => '1.0.0']]]]]],
]);

test('published packages exclude development artifacts from Git archives', function (string $path): void {
    $attributes = (string) file_get_contents(dirname($path).'/.gitattributes');

    foreach (['tests', 'js', 'node_modules', 'phpunit.xml', 'testbench.yaml', 'infection.json5', 'composer-dependency-analyser.php', '.phpunit.cache'] as $entry) {
        expect($attributes)->toMatch('/^\/'.preg_quote($entry, '/').'\s+export-ignore\s*$/m');
    }
})->with('published Composer manifests');
