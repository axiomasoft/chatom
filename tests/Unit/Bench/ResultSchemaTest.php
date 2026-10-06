<?php

declare(strict_types=1);

use Chatom\Bench\Results\ResultFile;
use Chatom\Tests\Support\Bench\ResultFixture;

it('accepts the example result', function (): void {
    expect(ResultFile::violations(ResultFixture::make()))->toBe([]);
});

it('rejects a result without a commit', function (): void {
    $result = ResultFixture::make();
    unset($result['commit']);

    expect(ResultFile::violations($result))->not->toBe([]);
});

it('rejects structural violations', function (string $field, mixed $value): void {
    $result = ResultFixture::make();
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
    $result = ResultFixture::make();
    unset($result['commit']);

    ResultFile::write(sys_get_temp_dir(), 'never-written.json', $result);
})->throws(RuntimeException::class);

it('round-trips a valid result through disk', function (): void {
    $directory = sys_get_temp_dir().'/chatom-bench-'.getmypid();
    $path = ResultFile::write($directory, 'result.json', ResultFixture::make());

    try {
        expect(ResultFile::read($path))->toBe(json_decode(json_encode(ResultFixture::make()), true));
    } finally {
        @unlink($path);
        @rmdir($directory);
    }
});
