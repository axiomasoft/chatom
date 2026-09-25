#!/usr/bin/env php
<?php

declare(strict_types=1);

$out = $argv[1] ?? '';
$source = $argv[2] ?? '-';

if ($out === '') {
    fwrite(STDERR, "usage: p12-qualify-receipt.php <out.json> [-|payload.json]\n");
    exit(1);
}

$payload = $source === '-' ? (string) stream_get_contents(STDIN) : (string) file_get_contents($source);
$receipt = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
$receipt['observed_at'] = $receipt['observed_at'] ?? gmdate('c');
$receipt['candidate_version'] = $receipt['candidate_version'] ?? '0.5.0';
$receipt['command'] = $receipt['command'] ?? 'scripts/p12-qualify-packed.sh';

$dir = dirname($out);

if (! is_dir($dir) && ! mkdir($dir, 0777, true) && ! is_dir($dir)) {
    fwrite(STDERR, "unable to create {$dir}\n");
    exit(1);
}

file_put_contents($out, json_encode($receipt, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
fwrite(STDOUT, "receipt: {$out}\n");
