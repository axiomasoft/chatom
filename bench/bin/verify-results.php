<?php

declare(strict_types=1);

/**
 * `php bench/bin/verify-results.php <dir>`: every profile of bench/profiles.json has a valid result of format v1 in the
 * directory, with at least three repetitions, a p95 variation and top statements per operation, an error rate of at most
 * 1%, no profiler attached, and one commit shared with `manifest.json`. Exit 0 or 1; every violation is printed.
 */
require __DIR__.'/../../vendor/autoload.php';

use Chatom\Bench\Direct\ProfileCatalog;
use Chatom\Bench\Results\HostProfile;
use Chatom\Bench\Results\ResultFile;

$directory = rtrim($argv[1] ?? '', '/');

if ($directory === '' || ! is_dir($directory)) {
    fwrite(STDERR, "usage: verify-results.php <dir>\n");
    exit(2);
}

$problems = [];
$hostProfile = HostProfile::fromEnvironment();
$manifestPath = $directory.'/manifest.json';
$manifest = is_file($manifestPath) ? json_decode((string) file_get_contents($manifestPath), true) : null;

if (! is_array($manifest) || ! isset($manifest['commit'])) {
    $problems[] = 'manifest.json is missing or has no commit';
}

if ($hostProfile instanceof HostProfile && ($manifest['host_profile'] ?? null) !== $hostProfile->id()) {
    $problems[] = "manifest host_profile differs from local profile [{$hostProfile->id()}]";
}

foreach (ProfileCatalog::load()->all() as $entry) {
    $file = $directory.'/'.$entry['id'].'.json';

    if (! is_file($file)) {
        $problems[] = $entry['id'].': no result';

        continue;
    }

    $result = ResultFile::read($file);

    if ($hostProfile instanceof HostProfile) {
        foreach ($hostProfile->resultViolations($result) as $violation) {
            $problems[] = $entry['id'].': '.$violation;
        }

        $manifestMode = is_array($manifest) ? ($manifest['profiles'][$entry['id']]['mode'] ?? null) : null;

        if ($manifestMode !== $hostProfile->mode($entry['id'])) {
            $problems[] = $entry['id'].': manifest mode differs from local host profile';
        }
    }

    foreach (ResultFile::violations($result) as $violation) {
        $problems[] = $entry['id'].': schema '.$violation;
    }

    if (($result['timing']['reps'] ?? 0) < 3 || count($result['reps'] ?? []) < 3) {
        $problems[] = $entry['id'].': fewer than 3 repetitions';
    }

    foreach ($result['summary'] ?? [] as $op => $summary) {
        if (! array_key_exists('cv_p95', $summary)) {
            $problems[] = $entry['id'].": op {$op} has no cv_p95";
        }
    }

    if (! array_key_exists('statements_top', $result['db'] ?? [])) {
        $problems[] = $entry['id'].': db.statements_top missing';
    }

    if (($result['environment']['profiler'] ?? null) !== null) {
        $problems[] = $entry['id'].': a profiler was attached';
    }

    foreach ($result['reps'] ?? [] as $index => $rep) {
        $calls = ($rep['ops'] ?? 0) + ($rep['errors'] ?? 0);

        $ceiling = $hostProfile?->mode($entry['id']) === 'ceiling';

        if (! $ceiling && $calls > 0 && ($rep['errors'] ?? 0) / $calls > 0.01) {
            $problems[] = $entry['id'].': repetition '.($index + 1).' has more than 1% errors';
        }
    }

    if (is_array($manifest) && ! in_array($result['commit'] ?? null, $manifest['commits'] ?? [$manifest['commit'] ?? null], true)) {
        $problems[] = $entry['id'].': commit differs from manifest.json';
    }

    if (is_array($manifest) && ($result['dataset']['tier'] ?? null) !== ($manifest['tier'] ?? null)) {
        $problems[] = $entry['id'].': tier differs from manifest.json';
    }
}

foreach ($problems as $problem) {
    fwrite(STDERR, $problem."\n");
}

echo $problems === [] ? "OK: {$directory}\n" : count($problems)." problem(s) in {$directory}\n";
exit($problems === [] ? 0 : 1);
