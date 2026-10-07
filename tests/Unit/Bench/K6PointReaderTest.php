<?php

declare(strict_types=1);

use Chatom\Bench\Results\K6PointReader;
use Chatom\Bench\Results\Percentiles;

/** @param list<array<string, mixed>> $lines */
function k6Fixture(array $lines, bool $gzip = false): string
{
    $path = sys_get_temp_dir().'/k6-'.uniqid().($gzip ? '.gz' : '.ndjson');
    $body = implode("\n", array_map(static fn (array $line): string => json_encode($line), $lines))."\n";
    file_put_contents($path, $gzip ? gzencode($body) : $body);

    return $path;
}

function k6Point(string $metric, float|int $value, string $time, array $tags): array
{
    return ['type' => 'Point', 'metric' => $metric, 'data' => ['time' => $time, 'value' => $value, 'tags' => $tags]];
}

it('turns measure-phase points into per-operation latencies', function (bool $gzip): void {
    $lines = [['type' => 'Metric', 'data' => ['name' => 'http_req_duration'], 'metric' => 'http_req_duration']];

    foreach (range(1, 100) as $i) {
        $lines[] = k6Point('http_req_duration', $i, '2026-10-07T10:00:'.str_pad((string) intdiv($i, 4), 2, '0', STR_PAD_LEFT).'.000Z', ['op' => 'send', 'phase' => 'measure']);
    }

    $lines[] = k6Point('http_req_duration', 9999, '2026-10-07T10:00:01.000Z', ['op' => 'send', 'phase' => 'warmup']);
    $lines[] = k6Point('http_req_duration', 5, '2026-10-07T10:00:02.000Z', ['phase' => 'measure']);
    $lines[] = k6Point('http_req_duration', 7, '2026-10-07T10:00:03.000Z', ['op' => 'history', 'phase' => 'measure']);
    $lines[] = k6Point('http_req_failed', 1, '2026-10-07T10:00:03.000Z', ['op' => 'send', 'phase' => 'measure']);
    $lines[] = k6Point('http_req_failed', 0, '2026-10-07T10:00:03.000Z', ['op' => 'send', 'phase' => 'measure']);
    $lines[] = k6Point('dropped_iterations', 3, '2026-10-07T10:00:03.000Z', ['phase' => 'measure']);
    $lines[] = k6Point('dropped_iterations', 2, '2026-10-07T10:00:04.000Z', ['phase' => 'measure']);

    $read = K6PointReader::read(k6Fixture($lines, $gzip));

    expect(array_keys($read['latencies']))->toEqualCanonicalizing(['send', 'history'])
        ->and($read['latencies']['send'])->toHaveCount(100)
        ->and(Percentiles::of($read['latencies']['send'], 95))->toBe(95.0)
        ->and(Percentiles::of($read['latencies']['send'], 99))->toBe(99.0)
        ->and($read['errors'])->toBe(1)
        ->and($read['dropped'])->toBe(5)
        ->and($read['window_s'])->toBeGreaterThanOrEqual(1.0);
})->with([[false], [true]]);

it('fails on a missing file', function (): void {
    K6PointReader::read('/nonexistent/k6.ndjson');
})->throws(RuntimeException::class);

it('rejects duration samples without a measurement timestamp', function (): void {
    $point = k6Point('http_req_duration', 5, '2026-10-07T10:00:01Z', ['op' => 'send', 'phase' => 'measure']);
    unset($point['data']['time']);
    $path = k6Fixture([$point]);

    try {
        expect(fn () => K6PointReader::read($path))->toThrow(ValueError::class);
    } finally {
        unlink($path);
    }
});
