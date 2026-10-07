<?php

declare(strict_types=1);

use Chatom\Bench\Results\Comparison;
use Chatom\Bench\Results\ResultFile;
use Chatom\Bench\Results\SweepEvidence;
use Chatom\Tests\Support\Bench\ResultFixture;
use Symfony\Component\Process\Process;

it('normalizes only the legacy sweep outcome in memory without rewriting evidence', function (): void {
    $path = dirname(__DIR__, 3).'/bench/baselines/ci/D-SWEEP.json';
    $before = file_get_contents($path);
    $legacy = ResultFile::read($path);
    expect($legacy['profile']['params'])->not->toHaveKey('pending_after_last_rep')
        ->and($legacy['outcome'])->toBe(['command_exit' => null, 'pending' => 1000, 'cleanup_status' => 'failed'])
        ->and(ResultFile::violations($legacy))->toBe([])
        ->and(file_get_contents($path))->toBe($before);
    $a = json_decode($before, true);
    $b = $a;
    $b['profile']['params']['pending_after_last_rep'] = 0;
    Comparison::compatible($a, $b);
    $other = ResultFixture::make();
    $other['profile']['params']['pending_after_last_rep'] = 42;
    expect(ResultFile::normalize($other))->toBe($other);
});

it('keeps identical workload inputs compatible while exposing different cleanup outcomes', function (): void {
    $a = ResultFixture::make('D-SWEEP');
    $b = $a;
    $a['outcome'] = ['command_exit' => 1, 'pending' => 10, 'cleanup_status' => 'failed'];
    $b['outcome'] = ['command_exit' => 0, 'pending' => 0, 'cleanup_status' => 'healthy'];
    Comparison::compatible($a, $b);
    expect(ResultFile::cleanup($a)['cleanup_status'])->toBe('failed')
        ->and(ResultFile::cleanup($b)['cleanup_status'])->toBe('healthy');
});

it('checks the original blob inventory even when rows and reported cleanup are healthy', function (): void {
    $result = ResultFixture::make('D-SWEEP');
    $result['profile']['params']['staging_rows'] = 1;
    $result['reps'][0]['outcome'] = ['command_exit' => 0, 'pending' => 0, 'cleanup_status' => 'healthy', 'staging_keys' => ['chatom/bench-staging/a1'], 'remaining_keys' => []];
    SweepEvidence::check($result, static fn (): bool => false);
    expect(fn () => SweepEvidence::check($result, static fn (): bool => true))->toThrow(RuntimeException::class, 'still exists');
    $result['reps'][0]['outcome']['command_exit'] = 1;
    expect(fn () => SweepEvidence::check($result, static fn (): bool => false))->toThrow(RuntimeException::class, 'healthy');
    $result['reps'][0]['outcome']['command_exit'] = 0;
    $result['reps'][0]['outcome']['staging_keys'] = [];
    expect(fn () => SweepEvidence::check($result, static fn (): bool => false))->toThrow(RuntimeException::class, 'inventory');
});

it('never reports a failed historical cleanup as healthy PASS', function (): void {
    $path = dirname(__DIR__, 3).'/bench/baselines/ci/D-SWEEP.json';
    $process = new Process([PHP_BINARY, dirname(__DIR__, 3).'/bench/bin/compare.php', '--gate=repro', '--base='.$path, '--head='.$path], env: ['BENCH_HOST_CONFIG' => false]);
    $process->run();
    expect($process->getExitCode())->toBe(1, $process->getErrorOutput())
        ->and(json_decode($process->getOutput(), true)['profiles']['repro']['status'])->toBe('FAIL');
});

it('does not treat a sweep with missing outcome as proven healthy', function (): void {
    expect(ResultFile::cleanup(ResultFixture::make('D-SWEEP'))['cleanup_status'])->toBe('unknown');
});

it('refuses cleanup proof when original blob lookup fails', function (): void {
    $result = ResultFixture::make('D-SWEEP');
    $result['profile']['params']['staging_rows'] = 1;
    $result['reps'][0]['outcome'] = ['command_exit' => 0, 'pending' => 0, 'cleanup_status' => 'healthy', 'staging_keys' => ['chatom/bench-staging/a1'], 'remaining_keys' => []];
    foreach (['403 Forbidden', '503 Service Unavailable', 'Request timed out'] as $failure) {
        expect(fn () => SweepEvidence::check($result, static fn (): bool => throw new RuntimeException($failure)))
            ->toThrow(RuntimeException::class, $failure);
    }
});
