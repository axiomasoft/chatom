#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once __DIR__.'/p12-candidate-gate.php';

$root = dirname(__DIR__);
$dist = $root.'/dist/p12.1';
$inventoryFile = $root.'/docs/reference/generated/public-exports.json';
$outDir = $root.'/tests/Consumers/P12/receipts';

if (! is_file($inventoryFile)) {
    fwrite(STDERR, "missing {$inventoryFile}\n");
    exit(1);
}

$inventory = json_decode((string) file_get_contents($inventoryFile), true, 512, JSON_THROW_ON_ERROR);
$report = [
    'row_id' => 'npm-export-map',
    'status' => 'green',
    'expect' => 'green',
    'candidate_version' => P12_CANDIDATE_VERSION,
    'observed_at' => gmdate('c'),
    'command' => 'scripts/p12-qualify-exports.php',
    'npm' => [],
    'php_contracts_in_engine_zip' => [],
    'classifications' => [],
];

$tarballFor = static function (string $name): ?string {
    $map = [
        '@chatom/client' => 'npm/chatom-client-0.5.0.tgz',
        '@chatom/vue' => 'npm/chatom-vue-0.5.0.tgz',
        '@chatom/forum' => 'npm/chatom-forum-0.5.0.tgz',
        '@chatom/react' => 'npm/chatom-react-0.5.0.tgz',
        '@chatom/poll' => 'npm/chatom-poll-0.5.0.tgz',
        '@chatom/voice' => 'npm/chatom-voice-0.5.0.tgz',
        '@chatom/widget' => 'npm/chatom-widget-0.5.0.tgz',
    ];

    return $map[$name] ?? null;
};

foreach ($inventory['npm'] as $pkg) {
    $rel = $tarballFor($pkg['name']);

    if ($rel === null) {
        $report['classifications'][] = [
            'package' => $pkg['name'],
            'disposition' => 'not-releasable-or-unmapped',
        ];

        continue;
    }
    $path = $dist.'/'.$rel;

    if (! is_file($path)) {
        fwrite(STDERR, "missing {$path}\n");
        exit(1);
    }
    $listing = p12CandidateArchiveListing($path);
    $pkgJson = null;
    $ph = popen('tar -xOf '.escapeshellarg($path).' package/package.json', 'r');

    if ($ph === false) {
        fwrite(STDERR, "cannot read package.json from {$path}\n");
        exit(1);
    }
    $pkgJson = json_decode((string) stream_get_contents($ph), true, 512, JSON_THROW_ON_ERROR);
    pclose($ph);

    $files = $pkgJson['files'] ?? [];
    $exports = $pkgJson['exports'] ?? [];
    $rows = [];
    foreach ($exports as $exportKey => $target) {
        $targets = is_array($target) ? array_values($target) : [$target];
        $resolved = [];
        foreach ($targets as $item) {
            if (! is_string($item)) {
                continue;
            }
            $relative = ltrim($item, './');
            $inTarball = false;

            if (str_contains($relative, '*')) {
                $pattern = '#^package/'.str_replace('\\*', '[^/]+', preg_quote($relative, '#')).'$#';
                foreach ($listing as $entry) {
                    if (preg_match($pattern, $entry) === 1) {
                        $inTarball = true;

                        break;
                    }
                }
            } else {
                $inTarball = in_array('package/'.$relative, $listing, true);
            }
            $resolved[] = [
                'target' => $item,
                'in_tarball' => $inTarball,
                'in_files_dist_only' => in_array('dist', $files, true) && str_starts_with($relative, 'src/'),
            ];

            if (! $inTarball) {
                $report['classifications'][] = [
                    'package' => $pkg['name'],
                    'export' => $exportKey,
                    'target' => $item,
                    'disposition' => 'packed-missing',
                    'semver' => 'packaging defect versus advertised export; target is absent from packed files',
                ];
            }
        }
        $rows[] = [
            'export' => $exportKey,
            'targets' => $resolved,
        ];
    }
    $report['npm'][] = [
        'name' => $pkg['name'],
        'artifact' => $rel,
        'digest' => hash_file('sha256', $path),
        'files' => $files,
        'inventory_exports' => $pkg['exports'],
        'packed_exports' => $rows,
        'forum_vue_in_tarball' => $pkg['name'] === '@chatom/forum'
            && in_array('package/dist/vue/index.js', $listing, true),
    ];
}

$engineZip = $dist.'/php/axioma-studio-chatom-0.5.0.zip';
$engineListing = p12CandidateArchiveListing($engineZip);
$missingContracts = [];
foreach ($inventory['php']['contracts'] as $fqcn) {
    $file = 'src/'.str_replace('\\', '/', preg_replace('/^Chatom\\\\/', '', $fqcn)).'.php';
    $present = in_array($file, $engineListing, true);
    $report['php_contracts_in_engine_zip'][] = [
        'fqcn' => $fqcn,
        'file' => $file,
        'present' => $present,
    ];

    if (! $present) {
        $missingContracts[] = $fqcn;
    }
}

if ($missingContracts !== []) {
    $report['status'] = 'red';
    $report['classifications'][] = [
        'package' => 'axioma-studio/chatom',
        'disposition' => 'missing-php-contracts-in-zip',
        'contracts' => $missingContracts,
    ];
}

$packedMissing = array_values(array_filter(
    $report['classifications'],
    static fn (array $row): bool => ($row['disposition'] ?? '') === 'packed-missing',
));

if ($packedMissing !== []) {
    $report['status'] = 'red';
}

if (! is_dir($outDir) && ! mkdir($outDir, 0777, true) && ! is_dir($outDir)) {
    fwrite(STDERR, "unable to create {$outDir}\n");
    exit(1);
}

$out = $outDir.'/npm-export-map.json';
file_put_contents($out, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
fwrite(STDOUT, "receipt: {$out}\n");
fwrite(STDOUT, 'packed-missing: '.count($packedMissing)."\n");
exit($report['status'] === 'green' ? 0 : 1);
