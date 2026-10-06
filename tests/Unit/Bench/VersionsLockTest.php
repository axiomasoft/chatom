<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;

function benchLock(): array
{
    return json_decode((string) file_get_contents(dirname(__DIR__, 3).'/bench/versions.lock.json'), true, flags: JSON_THROW_ON_ERROR);
}

it('pins every compose image to the tag and digest of the lock file', function (): void {
    $compose = Yaml::parseFile(dirname(__DIR__, 3).'/bench/compose.yaml');
    $pinned = [];

    foreach ($compose['services'] as $name => $service) {
        if (($service['image'] ?? '') === 'chatom-bench-app:local') {
            continue;
        }

        expect($service['image'] ?? null)->toBeString("service [{$name}] has no image");
        $pinned[] = $service['image'];
    }

    $expected = array_map(static fn (array $image): string => $image['ref'].'@'.$image['digest'], array_values(benchLock()['images']));

    foreach ($pinned as $image) {
        expect($expected)->toContain($image);
    }

    expect($pinned)->not->toBeEmpty();
});

it('pins the application base image to the lock file', function (): void {
    $dockerfile = (string) file_get_contents(dirname(__DIR__, 3).'/bench/docker/app/Dockerfile');
    $php = benchLock()['images']['php'];

    expect($dockerfile)->toContain('FROM '.$php['ref'].'@'.$php['digest']);
});

it('keeps the SeaweedFS tag of the lock in step with its image', function (): void {
    $lock = benchLock();

    expect($lock['images']['seaweedfs']['ref'])->toBe('chrislusf/seaweedfs:'.$lock['seaweedfs_tag']);
});

it('has no floating image tag in the committed stand files', function (): void {
    $compose = (string) file_get_contents(dirname(__DIR__, 3).'/bench/compose.yaml');

    preg_match_all('/^\s+image:\s+(\S+)/m', $compose, $matches);

    foreach ($matches[1] as $image) {
        if (str_starts_with($image, '*') || $image === 'chatom-bench-app:local') {
            continue;
        }

        expect($image)->toContain('@sha256:');
    }
});
