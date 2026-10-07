<?php

declare(strict_types=1);

namespace ChatomTooling\Quality;

use RuntimeException;

final class MutationReport
{
    /** @param array<string, mixed> $report
     * @return array{total: int, killed: int, errors: int, timeouts: int, escaped: int, uncovered: int, msi: float, coveredMsi: float}
     */
    public static function scores(array $report): array
    {
        $stats = $report['stats'] ?? [];
        foreach (['totalMutantsCount', 'killedCount', 'killedByStaticAnalysisCount', 'notCoveredCount', 'escapedCount', 'errorCount', 'syntaxErrorCount', 'skippedCount', 'ignoredCount', 'timeOutCount'] as $key) {
            if (! isset($stats[$key]) || ! is_int($stats[$key]) || $stats[$key] < 0) {
                throw new RuntimeException('Malformed Infection stats: '.$key);
            }
        }

        // These reduce Infection's score denominator and require exact, reviewed justification.
        if ($stats['skippedCount'] !== 0 || $stats['ignoredCount'] !== 0) {
            throw new RuntimeException('Skipped/ignored mutants cannot shrink the source denominator');
        }
        $total = $stats['totalMutantsCount'];
        $killed = $stats['killedCount'] + $stats['killedByStaticAnalysisCount'];
        $errors = $stats['errorCount'] + $stats['syntaxErrorCount'];
        $timeouts = $stats['timeOutCount'];
        $escaped = $stats['escapedCount'];
        $uncovered = $stats['notCoveredCount'];

        if ($total === 0 || $total !== $killed + $errors + $timeouts + $escaped + $uncovered) {
            throw new RuntimeException('Zero executable mutants or inconsistent report totals');
        }
        $detected = $killed + $errors + $timeouts;
        $msi = 100.0 * $detected / $total;
        $coveredMsi = $total > $uncovered ? 100.0 * $detected / ($total - $uncovered) : 0.0;
        foreach (['msi' => $msi, 'coveredCodeMsi' => $coveredMsi] as $key => $score) {
            if (! isset($stats[$key]) || ! is_numeric($stats[$key]) || abs((float) $stats[$key] - $score) > 0.011) {
                throw new RuntimeException('Infection score schema mismatch: '.$key);
            }
        }

        return ['total' => $total, 'killed' => $killed, 'errors' => $errors, 'timeouts' => $timeouts, 'escaped' => $escaped, 'uncovered' => $uncovered, 'msi' => $msi, 'coveredMsi' => $coveredMsi];
    }

    /** @param array{0: int, 1: int} $thresholds
     * @return array<string, int|float>
     */
    public static function check(string $reportPath, string $fingerprint, array $thresholds): array
    {
        $identity = MutationPlan::json(dirname($reportPath).'/identity.json');

        if (($identity['fingerprint'] ?? '') !== $fingerprint || ($identity['reportSha256'] ?? '') !== (is_file($reportPath) ? hash_file('sha256', $reportPath) : '')) {
            throw new RuntimeException('Missing/stale mutation report fingerprint');
        }

        if (($identity['initialSuiteExit'] ?? null) !== 0 || ($identity['infectionExit'] ?? null) !== 0) {
            throw new RuntimeException('Original suite or Infection did not pass');
        }
        $scores = self::scores(MutationPlan::json($reportPath));

        if ($scores['msi'] < $thresholds[0] || $scores['coveredMsi'] < $thresholds[1]) {
            throw new RuntimeException(sprintf('Mutation thresholds failed: %.3f/%.3f; required %d/%d', $scores['msi'], $scores['coveredMsi'], ...$thresholds));
        }

        return $scores;
    }

    public static function ledger(string $root): void
    {
        $ledger = MutationPlan::json($root.'/tests/Arch/mutation-equivalents.json');
        $seen = [];
        foreach ($ledger['entries'] ?? [] as $entry) {
            foreach (['path', 'line', 'mutator', 'reason', 'test', 'sha256'] as $key) {
                if (! isset($entry[$key]) || $entry[$key] === '') {
                    throw new RuntimeException('Incomplete equivalent ledger entry: '.$key);
                }
            }
            $id = $entry['path'].':'.$entry['line'].':'.$entry['mutator'];

            if (isset($seen[$id]) || ! is_int($entry['line']) || $entry['line'] < 1 || preg_match('/[*?]|ignore-all/i', $entry['path'].$entry['mutator']) || ! is_file($root.'/'.$entry['path']) || ! is_file($root.'/'.$entry['test']) || hash_file('sha256', $root.'/'.$entry['path']) !== $entry['sha256'] || $entry['line'] > count(file($root.'/'.$entry['path']))) {
                throw new RuntimeException('Wildcard/duplicate/stale equivalent: '.$id);
            }
            $seen[$id] = true;
        }
    }
}
