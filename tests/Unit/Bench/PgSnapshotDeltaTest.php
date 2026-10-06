<?php

declare(strict_types=1);

use Chatom\Bench\Metrics\LockSampler;
use Chatom\Bench\Metrics\PgSnapshot;

function pgStatement(int $calls, float $time, int $rows = 0, string $query = 'select 1'): array
{
    return ['calls' => $calls, 'total_exec_time' => $time, 'rows' => $rows, 'shared_blks_hit' => $calls * 2, 'shared_blks_read' => $calls, 'wal_bytes' => $calls * 10, 'query' => $query];
}

function pgSnapshot(array $statements, int $wal, array $database = []): array
{
    return ['statements' => $statements, 'wal_bytes' => $wal, 'database' => $database + ['blks_hit' => 0, 'blks_read' => 0, 'deadlocks' => 0, 'xact_commit' => 0, 'xact_rollback' => 0]];
}

it('computes counter deltas and drops statements that did not run', function (): void {
    $begin = pgSnapshot(['1' => pgStatement(10, 5.0), '2' => pgStatement(4, 1.0)], 1000, ['blks_hit' => 100, 'deadlocks' => 1, 'xact_rollback' => 2]);
    $end = pgSnapshot(['1' => pgStatement(30, 25.0), '2' => pgStatement(4, 1.0), '3' => pgStatement(7, 9.0, 70, 'insert')], 5000, ['blks_hit' => 400, 'blks_read' => 100, 'deadlocks' => 3, 'xact_rollback' => 9]);

    $delta = PgSnapshot::delta($begin, $end);

    expect(array_keys($delta['statements']))->toBe([1, 3])
        ->and($delta['statements']['1']['calls'])->toBe(20)
        ->and($delta['statements']['1']['total_exec_time'])->toBe(20.0)
        ->and($delta['statements']['3']['rows'])->toBe(70)
        ->and($delta['wal_bytes'])->toBe(4000)
        ->and($delta['blks_hit'])->toBe(300)
        ->and($delta['deadlocks'])->toBe(2)
        ->and($delta['xact_rollback'])->toBe(7);
});

it('never reports a negative delta after a counter reset', function (): void {
    $delta = PgSnapshot::delta(pgSnapshot([], 900, ['blks_hit' => 50]), pgSnapshot([], 100, ['blks_hit' => 10]));

    expect($delta['wal_bytes'])->toBe(0)->and($delta['blks_hit'])->toBe(0);
});

it('sums deltas of several windows by query id', function (): void {
    $a = PgSnapshot::delta(pgSnapshot([], 0), pgSnapshot(['1' => pgStatement(2, 4.0)], 10, ['deadlocks' => 1]));
    $b = PgSnapshot::delta(pgSnapshot([], 0), pgSnapshot(['1' => pgStatement(3, 6.0), '2' => pgStatement(1, 1.0)], 20));

    $merged = PgSnapshot::merge([$a, $b]);

    expect($merged['statements']['1']['calls'])->toBe(5)
        ->and($merged['statements']['1']['total_exec_time'])->toBe(10.0)
        ->and($merged['statements'])->toHaveCount(2)
        ->and($merged['wal_bytes'])->toBe(30)
        ->and($merged['deadlocks'])->toBe(1);
});

it('builds the db block with the top statements by total time', function (): void {
    $statements = [];

    for ($i = 1; $i <= 25; $i++) {
        $statements[(string) $i] = pgStatement($i, (float) $i);
    }

    $delta = PgSnapshot::delta(pgSnapshot([], 0), pgSnapshot($statements, 64, ['blks_hit' => 90, 'blks_read' => 10]));
    $block = PgSnapshot::block($delta, ['samples' => 4, 'max_waiting' => 2, 'p95_waiting' => 1]);

    expect($block['statements_top'])->toHaveCount(20)
        ->and($block['statements_top'][0]['queryid'])->toBe('25')
        ->and($block['statements_top'][19]['queryid'])->toBe('6')
        ->and($block['statements_top'][0]['mean_ms'])->toBe(1.0)
        ->and($block['blks_hit_ratio'])->toBe(0.9)
        ->and($block['lock_wait'])->toBe(['samples' => 4, 'max_waiting' => 2, 'p95_waiting' => 1]);
});

it('reports a perfect hit ratio when no block was touched', function (): void {
    $block = PgSnapshot::block(PgSnapshot::delta(pgSnapshot([], 0), pgSnapshot([], 0)), LockSampler::summarize([]));

    expect($block['blks_hit_ratio'])->toBe(1.0)->and($block['lock_wait']['samples'])->toBe(0);
});

it('summarizes lock samples with nearest-rank p95', function (): void {
    expect(LockSampler::summarize([0, 0, 1, 3, 0, 2, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 5]))->toBe(['samples' => 20, 'max_waiting' => 5, 'p95_waiting' => 3]);
});
