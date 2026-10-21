#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once __DIR__.'/release/package-metadata.php';

/** @return array<string, string> */
function packageVersionChanges(string $root, string $package, string $version): array
{
    releaseSlug($package);
    releaseSemver($version);
    $manifest = releaseJson($root.'/composer.json');
    $previous = releaseVersion($manifest, $package);
    $owner = releaseJson($root.'/packages/'.$package.'/composer.json');
    $name = $owner['name'];
    $manifest['extra']['chatom']['packages'][$package] = $version;
    $manifests = ['composer.json' => $manifest];

    foreach (glob($root.'/packages/*/composer.json') ?: [] as $path) {
        $manifests[substr($path, strlen($root) + 1)] = releaseJson($path);
    }
    $changes = [];

    foreach ($manifests as $path => $data) {
        $original = releaseJson($root.'/'.$path);
        foreach ($data['repositories'] ?? [] as $index => $repository) {
            if (($repository['type'] ?? null) === 'path' && array_key_exists($name, $repository['options']['versions'] ?? [])) {
                $data['repositories'][$index]['options']['versions'][$name] = $version;
            }
        }

        if ($data === $original) {
            continue;
        }
        $contents = (string) file_get_contents($root.'/'.$path);
        $updated = json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).PHP_EOL;

        if ($updated !== $contents) {
            $changes[$path] = $updated;
        }
    }
    $npm = 'packages/'.$package.'/package.json';

    if (is_file($root.'/'.$npm)) {
        $data = releaseJson($root.'/'.$npm);
        $data['version'] = $version;
        $contents = (string) file_get_contents($root.'/'.$npm);
        $updated = json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).PHP_EOL;
        // npm manifests use two spaces.
        $updated = preg_replace_callback('/^ +/m', static fn (array $match): string => str_repeat(' ', intdiv(strlen($match[0]), 2)), $updated);

        if ($updated !== $contents) {
            $changes[$npm] = $updated;
        }
    }
    $changelog = 'packages/'.$package.'/CHANGELOG.md';
    $contents = file_get_contents($root.'/'.$changelog);

    if ($contents === false) {
        throw new RuntimeException('Cannot read '.$changelog);
    }
    $heading = '## ['.$version.'] - Unreleased';
    $updated = preg_replace('/^## \['.preg_quote($previous, '/').'\] - Unreleased$/m', $heading, $contents, 1, $count);

    if ($count === 0 && ! str_contains($contents, $heading)) {
        $updated = preg_replace('/^## /m', $heading."\n\n## ", $contents, 1, $count);

        if ($count === 0) {
            $updated = rtrim($contents)."\n\n".$heading."\n";
        }
    }

    if ($updated !== $contents) {
        $changes[$changelog] = $updated;
    }

    return $changes;
}

try {
    $options = [];

    foreach (array_slice($argv, 1) as $argument) {
        if ($argument === '--dry-run') {
            $options['dry-run'] = true;
        } elseif (preg_match('/^--(package|to)=(.+)$/D', $argument, $match) && ! isset($options[$match[1]])) {
            $options[$match[1]] = $match[2];
        } else {
            throw new InvalidArgumentException('Usage: bump-version.php --package=<slug> --to=<semver> [--dry-run]');
        }
    }

    if (! isset($options['package'], $options['to'])) {
        throw new InvalidArgumentException('Usage: bump-version.php --package=<slug> --to=<semver> [--dry-run]');
    }
    $root = dirname(__DIR__);
    $changes = packageVersionChanges($root, $options['package'], $options['to']);

    foreach ($changes as $path => $contents) {
        echo $path.PHP_EOL;

        if (! isset($options['dry-run']) && file_put_contents($root.'/'.$path, $contents) === false) {
            throw new RuntimeException('Cannot update '.$path);
        }
    }
    printf("%s%s -> %s: %d files.\n", isset($options['dry-run']) ? 'Dry run: ' : '', $options['package'], $options['to'], count($changes));
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
}
