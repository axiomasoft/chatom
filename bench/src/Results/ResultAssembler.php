<?php

declare(strict_types=1);

namespace Chatom\Bench\Results;

use Chatom\Bench\Metrics\LockSampler;
use Chatom\Bench\Metrics\PgSnapshot;
use Illuminate\Database\Connection;

/** Assembles a result of format v1 from repetitions, database deltas and lock samples; shared by both drivers. */
final class ResultAssembler
{
    /**
     * @param  array<string, mixed>  $profile  `id`, `driver` and `params` of the profile
     * @param  list<array<string, mixed>>  $reps  output of {@see ResultBuilder::rep()}
     * @param  list<array{statements: array<string, array<string, int|float|string>>, wal_bytes: int, blks_hit: int, blks_read: int, deadlocks: int, xact_rollback: int}>  $deltas
     * @param  list<int>  $lockSamples
     * @param  array{lag_p95_ms: float, retries: int, dlq: int}|null  $queue
     * @return array<string, mixed>
     */
    public static function assemble(
        Connection $db,
        array $profile,
        string $primaryOp,
        string $tier,
        int $seed,
        string $manifestSha256,
        string $startedAt,
        int $workers,
        float $warmupS,
        float $durationS,
        array $reps,
        array $deltas,
        array $lockSamples,
        string $rawPath,
        string $rawSha256,
        ?array $queue = null,
        ?string $k6 = null,
    ): array {
        $meta = Environment::commit();
        $summary = ResultBuilder::summary($reps);
        $stable = ! isset($summary[$primaryOp]) || $summary[$primaryOp]['cv_p95'] <= ResultBuilder::STABLE_CV;
        $environment = Environment::collect($db, $workers);

        if ($k6 !== null) {
            $environment['k6'] = $k6;
        }

        $result = [
            'schema' => ResultFile::SCHEMA,
            'run_id' => sprintf('%s-%s-%s-%s', gmdate('Ymd'), substr($meta['commit'], 0, 7), $profile['id'], $tier),
            'commit' => $meta['commit'],
            'dirty' => $meta['dirty'],
            'started_at' => $startedAt,
            'profile' => [...$profile, 'params' => [...(array) ($profile['params'] ?? []), 'primary_op' => $primaryOp]],
            'dataset' => ['tier' => $tier, 'seed' => $seed, 'manifest_sha256' => $manifestSha256],
            'environment' => $environment,
            'timing' => ['warmup_s' => $warmupS, 'duration_s' => $durationS, 'reps' => count($reps)],
            'reps' => $reps,
            'summary' => $summary,
            'db' => PgSnapshot::block(PgSnapshot::merge($deltas), LockSampler::summarize($lockSamples)),
            'raw' => ['path' => $rawPath, 'sha256' => $rawSha256],
        ];

        if ($queue !== null) {
            $result['queue'] = $queue;
        }

        if (! $stable) {
            $result['stable'] = false;
        }

        return $result;
    }
}
