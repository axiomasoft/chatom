<?php

declare(strict_types=1);

/**
 * `php bench/bin/baseline-manifest.php <dir>`: writes `<dir>/manifest.json` from the results in the directory: the tier, the
 * commit(s) they were taken at, the host, the digest of `versions.lock.json` and the profiles with their stability.
 * Fails when the results disagree about the tier, the seed or the host. A baseline taken at several commits lists them all.
 */
require __DIR__.'/../../vendor/autoload.php';

use Chatom\Bench\Direct\ProfileCatalog;
use Chatom\Bench\Results\HostProfile;
use Chatom\Bench\Results\ResultFile;

$directory = rtrim($argv[1] ?? '', '/');

if ($directory === '' || ! is_dir($directory)) {
    fwrite(STDERR, "usage: baseline-manifest.php <dir>\n");
    exit(2);
}

$facts = ['commit' => [], 'tier' => [], 'host' => [], 'seed' => [], 'manifest_sha256' => []];
$profiles = [];
$hostProfile = HostProfile::fromEnvironment();

foreach (ProfileCatalog::load()->all() as $entry) {
    $file = $directory.'/'.$entry['id'].'.json';

    if (! is_file($file)) {
        fwrite(STDERR, "missing result: {$entry['id']}\n");
        exit(1);
    }

    $result = ResultFile::read($file);

    if ($hostProfile instanceof HostProfile && ($violations = $hostProfile->resultViolations($result)) !== []) {
        fwrite(STDERR, $entry['id'].': '.implode('; ', $violations)."\n");
        exit(1);
    }

    $facts['commit'][$result['commit']] = true;
    $facts['tier'][$result['dataset']['tier']] = true;
    $facts['seed'][$result['dataset']['seed']] = true;
    $facts['manifest_sha256'][$result['dataset']['manifest_sha256']] = true;
    $facts['host'][json_encode($result['environment']['host'])] = true;
    $profiles[$entry['id']] = [
        'driver' => $entry['driver'],
        'stable' => $result['stable'] ?? true,
        'dirty' => $result['dirty'],
        'reps' => $result['timing']['reps'],
        'rate_scale' => $result['profile']['params']['rate_scale'] ?? null,
        'mode' => $hostProfile?->mode($entry['id']) ?? 'gate',
        'reason' => $hostProfile?->reason($entry['id']),
    ];
}

$commits = array_keys($facts['commit']);
unset($facts['commit']);

foreach (['tier', 'host', 'seed'] as $fact) {
    if (count($facts[$fact]) !== 1) {
        fwrite(STDERR, "results disagree about {$fact}: ".implode(' | ', array_keys($facts[$fact]))."\n");
        exit(1);
    }
}

$first = ResultFile::read($directory.'/'.array_key_first($profiles).'.json');
$manifest = [
    'schema' => 'urn:chatom:bench:baseline:1',
    'host_profile' => $hostProfile?->id(),
    'host_label' => $hostProfile?->label(),
    'tier' => (string) array_key_first($facts['tier']),
    // One commit normally; several only when a fix to the measuring tools (never to the measured code) landed mid-baseline.
    'commit' => (string) end($commits),
    'commits' => $commits,
    'seed' => (int) array_key_first($facts['seed']),
    'host' => $first['environment']['host'],
    'limits' => $first['environment']['limits'],
    'versions_lock_sha256' => hash_file('sha256', __DIR__.'/../versions.lock.json'),
    'dataset_manifests' => array_keys($facts['manifest_sha256']),
    'profiles' => $profiles,
];

file_put_contents($directory.'/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
echo "wrote {$directory}/manifest.json\n";
