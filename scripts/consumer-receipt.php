<?php

declare(strict_types=1);

require_once __DIR__.'/package-source-hash.php';
require_once __DIR__.'/measure-package-budgets.php';

$rowFile = $argv[1] ?? '';
$appDir = $argv[2] ?? '';
$status = $argv[3] ?? '';
$artifactsDir = $argv[4] ?? '';
$receiptsDir = $argv[5] ?? '';

if ($rowFile === '' || $appDir === '' || $status === '' || $artifactsDir === '' || $receiptsDir === '') {
    fwrite(STDERR, "usage: consumer-receipt.php <row.json> <app-dir> <green|red> <artifacts> <receipts>\n");
    exit(1);
}

$row = json_decode(file_get_contents($rowFile), true, 512, JSON_THROW_ON_ERROR);
$artifactHashes = [];
$artifactMetrics = [];
foreach (glob($artifactsDir.'/*.zip') ?: [] as $zip) {
    $artifactHashes[basename($zip)] = hash_file('sha256', $zip);
    $artifactMetrics[basename($zip)] = packageBudgetArchive($zip);
}

$receipt = [
    'row_id' => $row['id'],
    'baseline' => $row['baseline'] ?? null,
    'profile' => $row['profile'] ?? null,
    'runtime' => $row['runtime'] ?? 'host',
    'expect' => $row['expect'],
    'status' => $status,
    'observed_at' => gmdate('c'),
    'php_cli' => PHP_VERSION,
    'composer' => trim((string) shell_exec('composer --version 2>/dev/null')),
    'artifact_sha256' => $artifactHashes,
    'artifact_metrics' => $artifactMetrics,
    'input_sha' => trim((string) shell_exec('git -C '.escapeshellarg(dirname(__DIR__)).' rev-parse HEAD')),
    'dependency_lock_sha256' => is_file($appDir.'/composer.lock') ? hash_file('sha256', $appDir.'/composer.lock') : null,
    'source_sha256' => [
        'axiomasoft/chatom' => chatomPackageSourceHash(dirname(__DIR__).'/packages/core'),
    ],
    'command' => 'scripts/test-consumer-install.sh',
];

if ($status === 'red') {
    $receipt['reason'] = $row['note'] ?? 'documented red row';
    $receipt['evidence'] = [
        'library_manifest_floor' => 'php ^8.2',
        'monorepo_pest' => trim((string) shell_exec('cd '.escapeshellarg(dirname(__DIR__)).' && composer show pestphp/pest 2>/dev/null | grep versions')),
    ];
} else {
    // What the packed install proved (scripts/test-consumer-install.sh): archive contents, install mode and the
    // owners of optional dependencies, and the deterministic smoke lines of the profile.
    $archiveCheck = $artifactsDir.'/archive-check.txt';
    $runtime = $appDir.'/runtime.json';
    $smoke = $appDir.'/smoke-uncached.txt';
    $receipt['evidence'] = [
        'archive_check' => is_file($archiveCheck) ? trim((string) file_get_contents($archiveCheck)) : null,
        'runtime' => is_file($runtime) ? json_decode((string) file_get_contents($runtime), true, 512, JSON_THROW_ON_ERROR) : null,
        'smoke' => is_file($smoke) ? array_values(array_filter(
            explode("\n", (string) file_get_contents($smoke)),
            static fn (string $line): bool => $line !== '' && ! str_starts_with($line, 'chatom-definitions-digest='),
        )) : null,
    ];
    $receipt['resolved'] = [
        'laravel/framework' => trim((string) shell_exec('cd '.escapeshellarg($appDir).' && composer show laravel/framework 2>/dev/null | grep versions')),
        'axiomasoft/chatom' => trim((string) shell_exec('cd '.escapeshellarg($appDir).' && composer show axiomasoft/chatom 2>/dev/null | grep versions')),
    ];
    $budget = $appDir.'/package-budgets.json';
    $receipt['package_budgets'] = is_file($budget) ? json_decode((string) file_get_contents($budget), true, flags: JSON_THROW_ON_ERROR) : null;
}

$out = rtrim($receiptsDir, '/').'/'.$row['id'].'.json';
file_put_contents($out, json_encode($receipt, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
fwrite(STDOUT, "receipt: {$out}\n");
