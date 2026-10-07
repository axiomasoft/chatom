<?php

declare(strict_types=1);

namespace Chatom\Bench\Results;

use DateTimeImmutable;
use RuntimeException;
use ValueError;

/**
 * Reads the NDJSON written by `k6 run --out json=<file>` (plain or `.gz`) and returns raw latencies per operation.
 * Only `Point` lines of the measure phase count (`phase=measure`): `http_req_duration` per `op` tag, `http_req_failed`
 * with value 1 as an error of that operation, `dropped_iterations` summed. The summary shape of k6 is never parsed (D26 R2).
 * A failed request also contributes its duration; with the error budget at 1% that cannot move a percentile.
 */
final class K6PointReader
{
    /**
     * @return array{latencies: array<string, list<float>>, errors: int, dropped: int, window_s: float, windows: array<string, float>}
     */
    public static function read(string $path): array
    {
        $handle = ! is_file($path) ? false : fopen(str_ends_with($path, '.gz') ? 'compress.zlib://'.$path : $path, 'rb');

        if ($handle === false) {
            throw new RuntimeException("Cannot read k6 output [{$path}].");
        }

        $latencies = [];
        $errors = 0;
        $dropped = 0;
        $first = [];
        $last = [];

        while (($line = fgets($handle)) !== false) {
            if (! str_contains($line, '"Point"')) {
                continue;
            }

            /** @var array{metric?: string, data?: array{time?: string, value?: int|float, tags?: array<string, string>}} $point */
            $point = json_decode($line, true);
            $metric = $point['metric'] ?? '';
            $data = $point['data'] ?? [];
            $tags = $data['tags'] ?? [];

            if ($metric === 'dropped_iterations') {
                $dropped += (int) ($data['value'] ?? 0);

                continue;
            }

            if (($tags['phase'] ?? null) !== 'measure' || ! isset($tags['op'])) {
                continue;
            }

            $op = $tags['op'];

            if ($metric === 'http_req_duration') {
                $latencies[$op][] = (float) ($data['value'] ?? 0);
                $first[$op] ??= $data['time'] ?? null;
                $last[$op] = $data['time'] ?? null;
            } elseif ($metric === 'http_req_failed' && (int) ($data['value'] ?? 0) === 1) {
                $errors++;
            }
        }

        fclose($handle);
        $windows = [];

        foreach ($latencies as $op => $_) {
            $windows[$op] = max(1.0, self::seconds($first[$op] ?? null, $last[$op] ?? null));
        }

        $first = array_filter($first, static fn (?string $value): bool => (bool) $value);
        $last = array_filter($last, static fn (?string $value): bool => (bool) $value);

        if ($latencies !== [] && ($first === [] || $last === [])) {
            throw new ValueError('Measurement duration samples require timestamps.');
        }
        $start = $first === [] ? null : min($first);
        $end = $last === [] ? null : max($last);

        return ['latencies' => $latencies, 'errors' => $errors, 'dropped' => $dropped, 'window_s' => max(1.0, self::seconds($start, $end)), 'windows' => $windows];
    }

    private static function seconds(?string $from, ?string $to): float
    {
        if ($from === null || $to === null) {
            return 0.0;
        }

        $end = new DateTimeImmutable($to);
        $start = new DateTimeImmutable($from);

        return (float) $end->format('U.u') - (float) $start->format('U.u');
    }
}
