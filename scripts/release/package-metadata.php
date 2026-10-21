<?php

declare(strict_types=1);

function releaseSlug(string $package): void
{
    if (preg_match('/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/D', $package) !== 1) {
        throw new RuntimeException('Invalid package slug: '.$package);
    }
}

function releaseSemver(string $version): void
{
    $number = '(?:0|[1-9][0-9]*)';
    $identifier = '(?:'.$number.'|[0-9]*[A-Za-z-][0-9A-Za-z-]*)';

    if (preg_match('/^'.$number.'\.'.$number.'\.'.$number.'(?:-'.$identifier.'(?:\.'.$identifier.')*)?(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?$/D', $version) !== 1) {
        throw new RuntimeException('Invalid SemVer: '.$version);
    }
}

/** @return array<string, mixed> */
function releaseJson(string $path): array
{
    $contents = file_get_contents($path);

    if ($contents === false) {
        throw new RuntimeException('Cannot read '.$path);
    }
    $data = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);

    if (! is_array($data)) {
        throw new RuntimeException('Expected JSON object: '.$path);
    }

    return $data;
}

/** @param array<string, mixed> $manifest */
function releaseVersion(array $manifest, string $package): string
{
    releaseSlug($package);
    $version = $manifest['extra']['chatom']['packages'][$package] ?? null;

    if (! is_string($version)) {
        throw new RuntimeException('Missing extra.chatom.packages.'.$package);
    }
    releaseSemver($version);

    return $version;
}
