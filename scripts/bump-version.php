#!/usr/bin/env php
<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

use Symfony\Component\Process\Process;

/** Read the single version authority without coercing malformed metadata. */
function currentReleaseVersion(string $root): string
{
    $contents = file_get_contents($root.'/composer.json');

    if ($contents === false) {
        throw new RuntimeException('Cannot read composer.json');
    }

    $manifest = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
    $version = $manifest['extra']['chatom']['release-version'] ?? null;

    if (! is_string($version) || $version === '') {
        throw new RuntimeException('Missing release-version in composer.json');
    }

    return $version;
}

try {
    $arguments = array_slice($argv, 1);
    $dryRun = in_array('--dry-run', $arguments, true);
    $arguments = array_values(array_filter($arguments, static fn (string $value): bool => $value !== '--dry-run'));
    $version = $arguments[0] ?? '';

    if (count($arguments) !== 1 || preg_match('/\A(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)(?:-(?:alpha|beta|rc)\.[1-9][0-9]*)?\z/', $version) !== 1) {
        throw new InvalidArgumentException('Usage: php scripts/bump-version.php VERSION [--dry-run]');
    }

    $root = dirname(__DIR__);
    $previous = currentReleaseVersion($root);
    $files = new Process(['git', 'ls-files', '-z'], $root);
    $files->mustRun();
    $changes = 0;

    foreach (explode("\0", rtrim($files->getOutput(), "\0")) as $relative) {
        // Historical audits, receipts and snapshots are evidence, not version metadata.
        if (preg_match('~^(?:audits/|plans/|tests/(?:Consumer|Consumers)/.*receipts/|tests/(?:Arch/__snapshots__|Golden)/|\.git)~', $relative) === 1
            || preg_match('/\.(?:json|php|md|ts|mjs|sh|ya?ml|lock)$/', $relative) !== 1
            || ! is_file($root.'/'.$relative)) {
            continue;
        }

        $contents = file_get_contents($root.'/'.$relative);

        if ($contents === false) {
            throw new RuntimeException('Cannot read '.$relative);
        }

        $updated = str_replace($previous, $version, $contents);

        if ($updated === $contents) {
            continue;
        }

        if (! $dryRun && file_put_contents($root.'/'.$relative, $updated) === false) {
            throw new RuntimeException('Cannot update '.$relative);
        }

        echo $relative.PHP_EOL;
        $changes++;
    }

    printf("%s%s -> %s: %d files. Regenerate contracts, wire types and references after applying.\n", $dryRun ? 'Dry run: ' : '', $previous, $version, $changes);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
}
