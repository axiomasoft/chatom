<?php

declare(strict_types=1);

namespace Chatom\Bench\Results;

/** Turns per-repetition measurements into the fields of result format v1. */
final class ResultBuilder
{
    /** A profile whose p95 varies more than this between repetitions is reported as unstable. */
    public const float STABLE_CV = 0.10;

    /**
     * One repetition from its raw samples.
     *
     * @param  array<string, list<float>>  $latencies  qualified operation → latencies of the successful calls (ms)
     * @param  array<string, float>  $windows  qualified operation → seconds of the measured window it ran in
     * @param  float  $seconds  total measured seconds of the repetition (the sum of its stage windows)
     * @return array<string, mixed>
     */
    public static function rep(array $latencies, int $errors, array $windows, float $seconds, int $retries = 0): array
    {
        $perOp = [];
        $throughput = [];
        $ops = 0;

        foreach ($latencies as $op => $values) {
            if ($values === []) {
                continue;
            }

            $perOp[$op] = [
                'p50' => round(Percentiles::of($values, 50), 3),
                'p95' => round(Percentiles::of($values, 95), 3),
                'p99' => round(Percentiles::of($values, 99), 3),
                'max' => round(max($values), 3),
            ];
            $window = max(1e-9, $windows[$op]);
            $throughput[$op] = round(count($values) / $window, 2);
            $ops += count($values);
        }

        return [
            'latency_ms' => $perOp,
            'throughput_per_s' => $seconds > 0 ? round($ops / $seconds, 2) : 0,
            'op_throughput_per_s' => $throughput,
            'ops' => $ops,
            'errors' => $errors,
            'dropped' => 0,
            'retries' => $retries,
        ];
    }

    /**
     * Median of the repetitions per operation, with the coefficient of variation of the p95.
     *
     * @param  list<array<string, mixed>>  $reps
     * @return array<string, array<string, float|int>>
     */
    public static function summary(array $reps): array
    {
        $ops = [];

        foreach ($reps as $rep) {
            foreach (array_keys($rep['latency_ms']) as $op) {
                $ops[$op] = true;
            }
        }

        $summary = [];

        foreach (array_keys($ops) as $op) {
            $p50 = $p95 = $p99 = $throughput = [];

            foreach ($reps as $rep) {
                if (! isset($rep['latency_ms'][$op])) {
                    continue;
                }

                $p50[] = $rep['latency_ms'][$op]['p50'];
                $p95[] = $rep['latency_ms'][$op]['p95'];
                $p99[] = $rep['latency_ms'][$op]['p99'];
                $throughput[] = $rep['op_throughput_per_s'][$op] ?? 0;
            }

            $summary[$op] = [
                'p50' => round(Percentiles::median($p50), 3),
                'p95' => round(Percentiles::median($p95), 3),
                'p99' => round(Percentiles::median($p99), 3),
                'cv_p95' => round(self::cv($p95), 4),
                'throughput_median' => round(Percentiles::median($throughput), 2),
            ];
        }

        return $summary;
    }

    /**
     * Coefficient of variation (population standard deviation over the mean); 0 for fewer than two values.
     *
     * @param  list<int|float>  $values
     */
    public static function cv(array $values): float
    {
        $count = count($values);

        if ($count < 2) {
            return 0.0;
        }

        $mean = array_sum($values) / $count;

        if ($mean == 0.0) {
            return 0.0;
        }

        $variance = array_sum(array_map(static fn (int|float $value): float => ($value - $mean) ** 2, $values)) / $count;

        return sqrt($variance) / $mean;
    }
}
