<?php

declare(strict_types=1);

namespace Chatom\Bench\Results;

use RuntimeException;

/** Same-host regression policies. Invalid or incomplete measurements never qualify as a pass. */
final class Comparison
{
    public const array SMOKE_PROFILES = ['D-SEND-MANY', 'D-HISTORY', 'D-REACTION-STORM'];

    /**
     * @param  list<float>  $base
     * @param  list<float>  $head
     * @return array{status: string, exit: int, ratio: float, delta_ms: float, spread: float}
     */
    public static function paired(array $base, array $head, float $threshold = 0.20, string $policy = 'pr'): array
    {
        PairedPolicy::threshold($policy, $threshold);

        if (count($base) !== 7 || count($head) !== 7) {
            throw new RuntimeException('Paired gate requires exactly seven pairs.');
        }
        $ratios = [];
        foreach ($base as $i => $value) {
            if ($value <= 0 || $head[$i] <= 0 || ! is_finite($value) || ! is_finite($head[$i])) {
                throw new RuntimeException('Every paired p95 must be finite and positive.');
            }
            $ratios[] = $head[$i] / $value;
        }
        $ratio = Percentiles::median($ratios);
        $delta = Percentiles::median($head) - Percentiles::median($base);
        $spread = Percentiles::median(array_map(static fn (float $r): float => abs($r - $ratio), $ratios));
        // The documented regression predicate takes precedence over noisy dispersion.
        $status = $ratio >= 1 + $threshold && ($policy === 'qualification' || $delta >= 5) ? 'FAIL' : ($spread > 0.10 ? 'INCONCLUSIVE' : 'PASS');

        return ['status' => $status, 'exit' => $status === 'FAIL' ? 1 : ($status === 'INCONCLUSIVE' ? 78 : 0), 'ratio' => $ratio, 'delta_ms' => $delta, 'spread' => $spread];
    }

    /** @param array<string, mixed> $result */
    public static function p95(array $result, bool $ceiling = false): float
    {
        ResultFile::assertValid($result);
        $op = $result['profile']['params']['primary_op'] ?? null;

        if (! is_string($op) || $op === '' || ($result['environment']['profiler'] ?? null) !== null) {
            throw new RuntimeException('A comparison requires a primary operation and unprofiled samples.');
        }
        $values = [];
        foreach ($result['reps'] as $rep) {
            $value = $rep['latency_ms'][$op]['p95'] ?? null;

            if (! is_numeric($value) || $value <= 0 || ! is_finite((float) $value) || $rep['ops'] <= 0) {
                throw new RuntimeException("Missing successful samples or positive p95 for [{$op}].");
            }

            if (! $ceiling && ($rep['errors'] / ($rep['ops'] + $rep['errors']) > 0.01 || $rep['dropped'] > 0)) {
                throw new RuntimeException('Errors or dropped iterations invalidate a gating measurement.');
            }
            $values[] = (float) $value;
        }

        return Percentiles::median($values);
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $head
     */
    public static function compatible(array $base, array $head, ?HostProfile $host = null): void
    {
        $base = ResultFile::normalize($base);
        $base['environment'] = Values::record($base['environment']);
        $base['timing'] = Values::record($base['timing']);
        $head = ResultFile::normalize($head);
        $head['environment'] = Values::record($head['environment']);
        $head['timing'] = Values::record($head['timing']);
        foreach (['profile', 'dataset'] as $key) {
            if ($base[$key] !== $head[$key]) {
                throw new RuntimeException("Incompatible {$key}: compare the same profile, inputs and dataset.");
            }
        }
        foreach (['host', 'limits', 'workers', 'php', 'laravel', 'postgres', 'opcache', 'fpm_max_children', 'k6', 'valkey'] as $key) {
            if (($base['environment'][$key] ?? null) !== ($head['environment'][$key] ?? null)) {
                throw new RuntimeException("Incompatible environment.{$key}: cross-host/configuration comparisons are forbidden.");
            }
        }
        foreach (['warmup_s', 'duration_s'] as $key) {
            if ($base['timing'][$key] !== $head['timing'][$key]) {
                throw new RuntimeException("Incompatible timing.{$key}.");
            }
        }

        if ($host instanceof HostProfile && ($host->resultViolations($base) !== [] || $host->resultViolations($head) !== [])) {
            throw new RuntimeException('Measurement host differs from the local host profile.');
        }
    }
}
