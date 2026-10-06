<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Bench;

/** A valid result of format v1: the truncated example of the dossier (Ex-8) completed with what its ellipses stand for. */
final class ResultFixture
{
    /**
     * @param  array<string, mixed>  $overrides  dotted-free top-level replacements
     * @return array<string, mixed>
     */
    public static function make(string $profile = 'D-SEND-MANY', string $driver = 'direct', int $reps = 1, array $overrides = []): array
    {
        $result = (function (): array {
            return [
                'schema' => 'urn:chatom:bench:result:1',
                'run_id' => '20261007-be32fe4-D-SEND-MANY-ci',
                'commit' => 'be32fe4e'.str_repeat('0', 32),
                'dirty' => false,
                'started_at' => '2026-10-07T10:00:00Z',
                'profile' => ['id' => 'D-SEND-MANY', 'driver' => 'direct', 'params' => ['workers' => 16]],
                'dataset' => ['tier' => 'ci', 'seed' => 20261006, 'manifest_sha256' => str_repeat('a', 64)],
                'environment' => [
                    'php' => '8.4.1', 'laravel' => '13.0.0', 'postgres' => '17.2',
                    'host' => ['cpu_model' => 'Intel(R) Xeon(R) CPU E5-2683 v4 @ 2.10GHz', 'cpus' => 32, 'mem_gib' => 31],
                    'limits' => ['pg' => ['cpus' => 4, 'mem' => '8g']],
                    'workers' => 16,
                ],
                'timing' => ['warmup_s' => 5, 'duration_s' => 20, 'reps' => 3],
                'reps' => [[
                    'latency_ms' => ['send' => ['p50' => 4.1, 'p95' => 9.8, 'p99' => 15.2, 'max' => 40.0]],
                    'throughput_per_s' => 2900, 'ops' => 58000, 'errors' => 0, 'dropped' => 0, 'retries' => 0,
                ]],
                'summary' => ['send' => ['p50' => 4.1, 'p95' => 9.9, 'p99' => 15.0, 'cv_p95' => 0.03, 'throughput_median' => 2890]],
                'db' => [
                    'statements_top' => [], 'wal_bytes' => 123456789, 'blks_hit_ratio' => 0.998, 'deadlocks' => 0, 'xact_rollback' => 0,
                    'lock_wait' => ['samples' => 80, 'max_waiting' => 3, 'p95_waiting' => 1],
                ],
                'raw' => ['path' => 'var/bench/20261007-be32fe4/', 'sha256' => str_repeat('b', 64)],
            ];
        })();
        $result['profile']['id'] = $profile;
        $result['profile']['driver'] = $driver;
        $result['profile']['params']['primary_op'] = 'send';
        $result['reps'] = array_fill(0, $reps, $result['reps'][0]);
        $result['timing']['reps'] = $reps;

        return [...$result, ...$overrides];
    }
}
