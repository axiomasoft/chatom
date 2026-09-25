<?php

declare(strict_types=1);

require_once __DIR__.'/package-source-hash.php';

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
foreach (glob($artifactsDir.'/*.zip') ?: [] as $zip) {
    $artifactHashes[basename($zip)] = hash_file('sha256', $zip);
}

$receipt = [
    'row_id' => $row['id'],
    'baseline' => $row['baseline'] ?? null,
    'expect' => $row['expect'],
    'status' => $status,
    'observed_at' => gmdate('c'),
    'php_cli' => PHP_VERSION,
    'composer' => trim((string) shell_exec('composer --version 2>/dev/null')),
    'artifact_sha256' => $artifactHashes,
    'source_sha256' => [
        'axioma-studio/chatom' => chatomPackageSourceHash(dirname(__DIR__).'/packages/core'),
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
    $receipt['resolved'] = [
        'laravel/framework' => trim((string) shell_exec('cd '.escapeshellarg($appDir).' && composer show laravel/framework 2>/dev/null | grep versions')),
        'axioma-studio/chatom' => trim((string) shell_exec('cd '.escapeshellarg($appDir).' && composer show axioma-studio/chatom 2>/dev/null | grep versions')),
    ];
}

$out = rtrim($receiptsDir, '/').'/'.$row['id'].'.json';
file_put_contents($out, json_encode($receipt, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
fwrite(STDOUT, "receipt: {$out}\n");
