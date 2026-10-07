<?php

declare(strict_types=1);

/** Allocate fresh names on the caller's PostgreSQL service and drop only names recorded as owned. */
$command = $argv[1] ?? '';
$ledger = $argv[2] ?? '';
$names = array_slice($argv, 3);

if (! in_array($command, ['create', 'drop'], true) || $ledger === '') {
    throw new RuntimeException('usage: databases.php create|drop <ownership-file> [names]');
}

if ($command === 'drop') {
    $names = is_file($ledger) ? file($ledger, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
}
foreach ($names as $name) {
    if (preg_match('/^chatom_perf_[a-z0-9_]+_bench$/', $name) !== 1) {
        throw new RuntimeException('Only owned chatom_perf_*_bench names may be allocated or dropped.');
    }
}
$pdo = new PDO('pgsql:host='.(getenv('DB_HOST') ?: '127.0.0.1').';port='.(getenv('DB_PORT') ?: '5432').';dbname=postgres', getenv('DB_USERNAME') ?: 'bench', getenv('DB_PASSWORD') ?: 'bench', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
foreach ($names as $name) {
    if ($command === 'create') {
        $pdo->exec('CREATE DATABASE "'.$name.'"');
        file_put_contents($ledger, $name."\n", FILE_APPEND);
    } else {
        $pdo->exec('DROP DATABASE "'.$name.'" WITH (FORCE)');
    }
}
