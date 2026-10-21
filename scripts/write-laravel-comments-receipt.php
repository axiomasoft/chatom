<?php

declare(strict_types=1);

require_once __DIR__.'/package-source-hash.php';

$root = $argv[1] ?? '';
$app = $argv[2] ?? '';
$reportFile = $argv[3] ?? '';
$p09File = $argv[4] ?? '';
$outDir = $argv[5] ?? '';
$artifacts = $argv[6] ?? '';

if ($root === '' || $app === '' || $reportFile === '' || $p09File === '' || $outDir === '' || $artifacts === '') {
    fwrite(STDERR, "usage: write-laravel-comments-receipt.php <root> <app> <report> <p09> <outDir> <artifacts>\n");
    exit(1);
}

$p09 = json_decode((string) file_get_contents($p09File), true, 512, JSON_THROW_ON_ERROR);
$report = json_decode((string) file_get_contents($reportFile), true, 512, JSON_THROW_ON_ERROR);
$version = json_decode((string) file_get_contents($root.'/composer.json'), true, flags: JSON_THROW_ON_ERROR)['extra']['chatom']['packages']['core'];
$core = 'axiomasoft-chatom-'.$version.'.zip';
$corePath = $artifacts.'/'.$core;
$artifactHashes = is_file($corePath) ? [$core => hash_file('sha256', $corePath)] : [];
$p09Core = $p09['artifact_sha256'][$core] ?? null;
$liveCore = $artifactHashes[$core] ?? null;
$sourceHash = chatomPackageSourceHash($root.'/packages/core');

if (! is_string($liveCore) || $liveCore === '') {
    fwrite(STDERR, "missing {$core} in artifacts\n");
    exit(1);
}

if ($liveCore !== $p09Core) {
    fwrite(STDERR, "Core archive differs from the packed core consumer receipt; rerun the core consumer cell\n");
    exit(1);
}

if ($sourceHash !== ($p09['source_sha256']['axiomasoft/chatom'] ?? null)) {
    fwrite(STDERR, "Core source differs from the packed core consumer receipt; rerun the core consumer cell\n");
    exit(1);
}

$run = static function (string $command): string {
    $out = shell_exec($command);

    return is_string($out) ? trim($out) : '';
};

$receipt = [
    'row_id' => 'laravel-comments-php84-l13-sqlite',
    'baseline' => 'B-SUPPORT-laravel-13',
    'expect' => 'green',
    'status' => 'green',
    'observed_at' => gmdate('c'),
    'php_cli' => PHP_VERSION,
    'composer' => $run('composer --version 2>/dev/null'),
    'artifact_sha256' => $artifactHashes,
    'source_sha256' => ['axiomasoft/chatom' => $sourceHash],
    'p09_cell' => 'cell-php84-l13-sqlite-core',
    'p09_core_sha256' => $p09Core,
    'p09_core_match' => $liveCore === $p09Core,
    'command' => 'scripts/test-laravel-reference-consumer.sh',
    'resolved' => [
        'laravel/framework' => $run('cd '.escapeshellarg($app).' && composer show laravel/framework 2>/dev/null | grep versions'),
        'axiomasoft/chatom' => $run('cd '.escapeshellarg($app).' && composer show axiomasoft/chatom 2>/dev/null | grep versions'),
    ],
    'report' => $report,
];

if (! is_dir($outDir) && ! mkdir($outDir, 0777, true) && ! is_dir($outDir)) {
    fwrite(STDERR, "unable to create {$outDir}\n");
    exit(1);
}

$out = rtrim($outDir, '/').'/laravel-comments-php84-l13-sqlite.json';
file_put_contents($out, json_encode($receipt, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
fwrite(STDOUT, "receipt: {$out}\n");
