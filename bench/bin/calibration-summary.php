<?php

declare(strict_types=1);

/** Summarize the five fixed experiments; derive a machine-local threshold without rerunning any measurements. */
require __DIR__.'/../../vendor/autoload.php';

use Chatom\Bench\Results\Comparison;
use Chatom\Bench\Results\ResultFile;

$directory = $argv[1] ?? '';
$reports = $hosts = [];
$maxDeviation = 0.0;
$failures = 0;
for ($i = 1; $i <= 5; $i++) {
    $reports[$i] = ResultFile::read($directory.'/aa-'.$i.'.json');
    $hosts[$i] = ResultFile::read($directory.'/aa-'.$i.'-environment.json');

    if ($hosts[$i]['host'] !== $hosts[1]['host']) {
        throw new RuntimeException('Calibration experiments must share one host.');
    }

    if ($hosts[$i]['candidate_sha256'] !== $hosts[1]['candidate_sha256']) {
        throw new RuntimeException('Measured sources changed between calibration experiments.');
    }
    $failures += $reports[$i]['exit'] === 1 ? 1 : 0;
    foreach ($reports[$i]['profiles'] as $report) {
        $maxDeviation = max($maxDeviation, abs($report['ratio'] - 1));
    }
}
$threshold = $failures > 0 ? max(0.20, 3 * $maxDeviation) : 0.20;
$text = "# P11.5 A/A calibration\n\nFive predeclared experiments; each uses one working tree, independent PostgreSQL databases, seven balanced pairs of the three smoke profiles, warm-up 5 s and measurement 20 s. No completed series was retried.\n\n";
$text .= 'Host: `'.json_encode($hosts[1]['host'], JSON_UNESCAPED_SLASHES).'`. Direct service-container measurements, without compose CPU limits or pg_stat_statements preload; the statement collector is empty by design. These are local calibration observations, never thresholds for another host.'."\n\n";
$text .= sprintf('Original relative threshold: 20%%; original FAIL experiments: %d; maximum median-ratio deviation: %.6f; calibrated local threshold: %.6f (max(20%%, 3 × maximum deviation) when a FAIL occurred). Absolute floor remains 5 ms. No new timed experiments were run to obtain the calibrated verdicts.', $failures, $maxDeviation, $threshold)."\n\n";
$text .= "| Run | Profile | Original verdict | Median ratio | Delta ms | MAD | Calibrated verdict |\n| --- | --- | --- | ---: | ---: | ---: | --- |\n";
$inconclusive = $remainingFailures = 0;
foreach ($reports as $i => $run) {
    $code = 0;
    foreach ($run['profiles'] as $id => $report) {
        $calibrated = Comparison::paired($report['base_p95_ms'], $report['head_p95_ms'], $threshold);
        $text .= sprintf('| %d | %s | %s | %.6f | %.3f | %.6f | %s |', $i, $id, $report['status'], $report['ratio'], $report['delta_ms'], $report['spread'], $calibrated['status'])."\n";

        if ($calibrated['exit'] === 1 || ($code === 0 && $calibrated['exit'] === 78)) {
            $code = $calibrated['exit'];
        }
    }
    $inconclusive += $code === 78 ? 1 : 0;
    $remainingFailures += $code === 1 ? 1 : 0;
}
$text .= sprintf("\nCalibrated experiment outcomes: %d FAIL, %d INCONCLUSIVE. Raw pair samples remain ignored under var/bench, and the five original JSON reports are retained next to this receipt. Machine-local threshold is passed via BENCH_PR_THRESHOLD; hosted CI needs its own A/A calibration before an owner makes it required.\n", $remainingFailures, $inconclusive);
file_put_contents($directory.'/calibration.md', $text);
file_put_contents(dirname(__DIR__, 2).'/var/bench/calibration-policy.local.json', json_encode(['host' => $hosts[1]['host'], 'relative_threshold' => $threshold, 'absolute_floor_ms' => 5, 'inconclusive' => $inconclusive], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
echo $text;
exit($remainingFailures === 0 && $inconclusive <= 1 ? 0 : 1);
