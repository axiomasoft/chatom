<?php

declare(strict_types=1);

/** @param list<string> $argv */
$matrixPath = $argv[1] ?? '';
$onlyId = $argv[2] ?? '';

if ($matrixPath === '') {
    fwrite(STDERR, "usage: consumer-matrix-rows.php <matrix.json> [row-id]\n");
    exit(1);
}

$matrix = json_decode(file_get_contents($matrixPath), true, 512, JSON_THROW_ON_ERROR);
$tmpdir = sys_get_temp_dir().'/chatom-consumer-rows';

if (! is_dir($tmpdir)) {
    mkdir($tmpdir, 0775, true);
}

$selected = 0;
foreach ($matrix['rows'] as $row) {
    if ($onlyId !== '' && $row['id'] !== $onlyId) {
        continue;
    }
    $path = $tmpdir.'/'.$row['id'].'.json';
    file_put_contents($path, json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    echo $path, "\n";
    $selected++;
}

// A requested row that does not exist must not turn into a run of nothing that reports success.
if ($selected === 0) {
    fwrite(STDERR, $onlyId === '' ? "consumer-matrix-rows: {$matrixPath} has no rows\n" : "consumer-matrix-rows: unknown row {$onlyId}\n");
    exit(1);
}
