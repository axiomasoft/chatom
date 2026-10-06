<?php

declare(strict_types=1);

use Chatom\Bench\Results\ResultFile;

/** The truncated example of the dossier (Ex-8), completed with the fields its ellipses stand for. */
function benchResultExample(): array
{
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
}

it('accepts the example result', function (): void {
    expect(ResultFile::violations(benchResultExample()))->toBe([]);
});

it('rejects a result without a commit', function (): void {
    $result = benchResultExample();
    unset($result['commit']);

    expect(ResultFile::violations($result))->not->toBe([]);
});

it('rejects structural violations', function (string $field, mixed $value): void {
    $result = benchResultExample();
    data_set($result, $field, $value);

    expect(ResultFile::violations($result))->not->toBe([]);
})->with([
    'wrong schema urn' => ['schema', 'urn:chatom:bench:result:2'],
    'unknown tier' => ['dataset.tier', 'huge'],
    'unknown driver' => ['profile.driver', 'grpc'],
    'no reps' => ['reps', []],
    'negative latency' => ['reps.0.latency_ms.send.p95', -1],
    'short digest' => ['dataset.manifest_sha256', 'abc'],
    'missing summary cv' => ['summary.send', ['p50' => 1, 'p95' => 1, 'p99' => 1, 'throughput_median' => 1]],
    'undeclared top-level field' => ['extra', true],
]);

it('names result files by date, short commit, profile and tier', function (): void {
    expect(ResultFile::fileName('20261007', 'be32fe4e1234', 'H-SEND-MANY', 'ref'))->toBe('20261007-be32fe4-H-SEND-MANY-ref.json');
});

it('refuses to write an invalid result', function (): void {
    $result = benchResultExample();
    unset($result['commit']);

    ResultFile::write(sys_get_temp_dir(), 'never-written.json', $result);
})->throws(RuntimeException::class);

it('round-trips a valid result through disk', function (): void {
    $directory = sys_get_temp_dir().'/chatom-bench-'.getmypid();
    $path = ResultFile::write($directory, 'result.json', benchResultExample());

    try {
        expect(ResultFile::read($path))->toBe(json_decode(json_encode(benchResultExample()), true));
    } finally {
        @unlink($path);
        @rmdir($directory);
    }
});
