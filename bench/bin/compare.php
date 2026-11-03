<?php

declare(strict_types=1);

/** Paired PR (0/1/78), same-host nightly (+25%), and repro (±15%); malformed evidence exits 2. */
ini_set('display_errors', 'stderr');

require __DIR__.'/../../vendor/autoload.php';

use Chatom\Bench\Direct\ProfileCatalog;
use Chatom\Bench\Results\Comparison;
use Chatom\Bench\Results\HostProfile;
use Chatom\Bench\Results\PairedPolicy;
use Chatom\Bench\Results\ResultFile;

$options = getopt('', ['gate:', 'base:', 'head:', 'pairs:', 'host-config:', 'threshold:', 'calibration-policy:', 'out:', 'policy:', 'profiles:']);

try {
    $gate = $options['gate'] ?? '';
    $host = isset($options['host-config']) ? HostProfile::read((string) $options['host-config']) : HostProfile::fromEnvironment();
    $policy = (string) ($options['policy'] ?? 'pr');
    $profiles = PairedPolicy::profiles(isset($options['profiles']) ? (string) $options['profiles'] : null);
    $threshold = PairedPolicy::threshold($policy, $options['threshold'] ?? null);

    if ($policy === 'qualification' && ($gate !== 'pr' || isset($options['calibration-policy']))) {
        throw new RuntimeException('Qualification requires the paired gate and cannot use PR calibration.');
    }

    if ($gate === 'pr' && ! isset($options['threshold']) && isset($options['calibration-policy'])) {
        $calibration = ResultFile::read((string) $options['calibration-policy']);

        if (! $host instanceof HostProfile || $host->host() !== $calibration['host']) {
            throw new RuntimeException('Calibration policy belongs to another host; provide this runner\'s own host profile.');
        }

        if (! isset($calibration['relative_threshold'])) {
            throw new RuntimeException('Calibration policy lacks relative_threshold.');
        }
        $threshold = PairedPolicy::threshold('pr', $calibration['relative_threshold']);
        $policy = 'pr';
    }
    $reports = [];
    $exit = 0;

    if ($gate === 'pr') {
        $directory = rtrim((string) ($options['pairs'] ?? ''), '/');

        if (! is_dir($directory)) {
            throw new RuntimeException('PR gate requires --pairs=<directory>.');
        }
        $found = array_map(basename(...), glob($directory.'/*', GLOB_ONLYDIR) ?: []);
        sort($found);
        $expected = $profiles;
        sort($expected);

        if ($found !== $expected) {
            throw new RuntimeException('Paired evidence must contain exactly the selected profiles.');
        }
        $anchor = null;
        $commits = null;
        foreach ($profiles as $id) {
            if (count(glob($directory.'/'.$id.'/*', GLOB_ONLYDIR) ?: []) !== 7) {
                throw new RuntimeException("{$id}: exactly seven pair directories required.");
            }
            $base = $head = $outcomes = [];
            $series = null;
            for ($pair = 1; $pair <= 7; $pair++) {
                $a = ResultFile::read("{$directory}/{$id}/{$pair}/base.json");
                $b = ResultFile::read("{$directory}/{$id}/{$pair}/head.json");
                Comparison::compatible($a, $b, $host);

                if ($a['profile']['id'] !== $id) {
                    throw new RuntimeException("{$id}: result belongs to another profile.");
                }
                $anchor ??= $a;

                if ($anchor['environment']['host'] !== $a['environment']['host'] || $anchor['dataset'] !== $a['dataset']) {
                    throw new RuntimeException('All pairs must run on one host and dataset.');
                }
                $commits ??= [$a['commit'], $b['commit']];

                if ($commits !== [$a['commit'], $b['commit']]) {
                    throw new RuntimeException('Revisions changed within the paired series.');
                }
                $series ??= $a;
                Comparison::compatible($series, $a, $host);
                $base[] = Comparison::p95($a);
                $outcomes[] = ['base' => ResultFile::cleanup($a), 'head' => ResultFile::cleanup($b)];
                $head[] = Comparison::p95($b);
            }
            $report = Comparison::paired($base, $head, $threshold, $policy);

            if (array_any($outcomes, static fn (array $pair): bool => ($pair['base']['cleanup_status'] ?? 'healthy') !== 'healthy' || ($pair['head']['cleanup_status'] ?? 'healthy') !== 'healthy')) {
                $report['status'] = 'FAIL';
                $report['exit'] = 1;
            }
            $reports[$id] = [...$report, 'outcomes' => $outcomes, 'base_p95_ms' => $base, 'head_p95_ms' => $head, 'commits' => $commits];

            if ($report['exit'] === 1 || ($exit === 0 && $report['exit'] === 78)) {
                $exit = $report['exit'];
            }
        }
    } elseif ($gate === 'nightly' || $gate === 'repro') {
        if ($gate === 'nightly') {
            if (! $host instanceof HostProfile) {
                throw new RuntimeException('Nightly requires --host-config for this machine\'s accepted baseline identity.');
            }
            foreach (['base', 'head'] as $side) {
                $manifest = ResultFile::read(($options[$side] ?? '').'/manifest.json');

                if (($manifest['host_profile'] ?? null) !== $host->id() || ($manifest['host'] ?? null) !== $host->host()) {
                    throw new RuntimeException("Nightly {$side} manifest belongs to another host profile.");
                }
            }
        }
        $ids = $gate === 'nightly' ? array_column(ProfileCatalog::load()->all(), 'id') : ['repro'];
        $catalogAnchor = null;
        foreach ($ids as $id) {
            $suffix = $gate === 'nightly' ? '/'.$id.'.json' : '';
            $a = ResultFile::read(($options['base'] ?? '').$suffix);
            $b = ResultFile::read(($options['head'] ?? '').$suffix);
            Comparison::compatible($a, $b, $host);
            $catalogAnchor ??= $a;

            if ($a['environment']['host'] !== $catalogAnchor['environment']['host'] || $a['dataset'] !== $catalogAnchor['dataset']) {
                throw new RuntimeException('Nightly catalog must share one host and dataset.');
            }

            if ($gate === 'nightly' && ($a['profile']['id'] !== $id || count($a['reps']) < 3 || count($b['reps']) < 3)) {
                throw new RuntimeException("{$id}: nightly requires matching catalog profiles and at least three repetitions.");
            }
            $ceiling = $host?->mode((string) $a['profile']['id']) === 'ceiling';
            $base = Comparison::p95($a, $ceiling);
            $head = Comparison::p95($b, $ceiling);
            $ratio = $head / $base;
            $unstable = $gate === 'nightly' && ($a['summary'][$a['profile']['params']['primary_op']]['cv_p95'] > 0.10 || $b['summary'][$b['profile']['params']['primary_op']]['cv_p95'] > 0.10);
            $status = $ceiling ? 'CEILING' : ($unstable ? 'INCONCLUSIVE' : (($gate === 'nightly' ? $ratio <= 1.25 : abs($ratio - 1) <= 0.15) ? 'PASS' : 'FAIL'));

            if ((ResultFile::cleanup($a)['cleanup_status'] ?? 'healthy') !== 'healthy' || (ResultFile::cleanup($b)['cleanup_status'] ?? 'healthy') !== 'healthy') {
                $status = 'FAIL';
            }
            $reports[$id] = ['outcomes' => ['base' => ResultFile::cleanup($a), 'head' => ResultFile::cleanup($b)], 'status' => $status, 'ratio' => $ratio, 'base_p95_ms' => $base, 'head_p95_ms' => $head, 'reason' => $ceiling ? $host?->reason((string) $a['profile']['id']) : null];

            if ($status === 'FAIL') {
                $exit = 1;
            } elseif ($status === 'INCONCLUSIVE' && $exit === 0) {
                $exit = 78;
            }
        }
    } else {
        throw new RuntimeException('usage: compare.php --gate=pr|nightly|repro --pairs=<dir> or --base=<path> --head=<path>');
    }

    $output = ['policy' => $gate === 'pr' ? $policy : null, 'selected_profiles' => $gate === 'pr' ? $profiles : $ids, 'gate' => $gate, 'exit' => $exit, 'threshold' => $gate === 'pr' ? $threshold : null, 'profiles' => $reports];
    $json = json_encode($output, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
    echo $json;

    if (isset($options['out'])) {
        file_put_contents((string) $options['out'], $json);
    }
    exit($exit);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage()."\n");
    exit(2);
}
