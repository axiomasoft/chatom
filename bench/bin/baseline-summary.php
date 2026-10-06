<?php

declare(strict_types=1);

/**
 * `php bench/bin/baseline-summary.php <tier-dir>...`: Markdown table of every operation of every result (p50/p95/p99,
 * throughput, CV of the p95, stability) plus the five costliest statements per profile. Prints to stdout.
 */
require __DIR__.'/../../vendor/autoload.php';

use Chatom\Bench\Direct\ProfileCatalog;
use Chatom\Bench\Results\ResultFile;

foreach (array_slice($argv, 1) as $directory) {
    $directory = rtrim($directory, '/');
    $manifest = json_decode((string) file_get_contents($directory.'/manifest.json'), true);
    printf("## Tier `%s` — commit `%s`\n\n", $manifest['tier'], substr($manifest['commit'], 0, 10));
    echo "| Profile | Operation | p50 ms | p95 ms | p99 ms | ops/s | CV p95 | Stable | Errors |\n|:--|:--|--:|--:|--:|--:|--:|:--|--:|\n";
    $statements = '';

    foreach (ProfileCatalog::load()->all() as $entry) {
        $result = ResultFile::read($directory.'/'.$entry['id'].'.json');
        $errors = array_sum(array_column($result['reps'], 'errors'));
        $stable = ($result['stable'] ?? true) ? 'yes' : '**unstable**';

        foreach ($result['summary'] as $op => $s) {
            printf("| %s | %s | %.2f | %.2f | %.2f | %.1f | %.3f | %s | %d |\n", $entry['id'], $op, $s['p50'], $s['p95'], $s['p99'], $s['throughput_median'], $s['cv_p95'], $stable, $errors);
        }

        $statements .= "\n**{$entry['id']}** (lock waiters max {$result['db']['lock_wait']['max_waiting']}, deadlocks {$result['db']['deadlocks']}, WAL ".round($result['db']['wal_bytes'] / 1048576, 1)." MiB)\n\n";

        foreach (array_slice($result['db']['statements_top'], 0, 5) as $statement) {
            $statements .= sprintf("- %d calls, %.0f ms total, %.2f ms mean — `%s`\n", $statement['calls'], $statement['total_ms'], $statement['mean_ms'], substr(preg_replace('/\s+/', ' ', $statement['query']), 0, 110));
        }
    }

    echo "\n### Top statements per profile\n".$statements."\n";
}
