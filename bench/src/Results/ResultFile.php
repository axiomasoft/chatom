<?php

declare(strict_types=1);

namespace Chatom\Bench\Results;

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use RuntimeException;

/**
 * Result format v1: validated against bench/schema/result.v1.json.
 *
 * @phpstan-type Host array{cpu_model: string, cpus: int, mem_gib: int|float}
 * @phpstan-type Limits array<string, array{cpus: int|float, mem: string}>
 * @phpstan-type ResultEnvironment array{php: string, laravel: string, postgres: string, host: Host, limits: Limits, valkey?: string, k6?: string, fpm_max_children?: int, workers?: int, opcache?: bool, profiler?: string|null}
 * @phpstan-type Outcome array{command_exit: int|null, pending: int|null, cleanup_status: string, staging_keys?: list<string>, remaining_keys?: list<string>}
 * @phpstan-type Rep array{latency_ms: array<string, array{p50: int|float, p95: int|float, p99: int|float, max: int|float}>, throughput_per_s: int|float, ops: int, errors: int, dropped: int, retries: int, op_throughput_per_s?: array<string, int|float>, outcome?: Outcome}
 * @phpstan-type Summary array<string, array{p50: int|float, p95: int|float, p99: int|float, cv_p95: int|float, throughput_median: int|float}>
 * @phpstan-type Result array{schema: string, run_id: string, commit: string, dirty: bool, started_at: string, profile: array{id: string, driver: string, params: array<string, mixed>}, dataset: array{tier: string, seed: int, manifest_sha256: string}, environment: ResultEnvironment, timing: array{warmup_s: int|float, duration_s: int|float, reps: int}, reps: list<Rep>, summary: Summary, db: array<string, mixed>, raw: array{path: string, sha256: string}, queue?: array<string, mixed>, stable?: bool, outcome?: Outcome}
 */
final class ResultFile
{
    public const string SCHEMA = 'urn:chatom:bench:result:1';

    public static function schemaPath(): string
    {
        return dirname(__DIR__, 2).'/schema/result.v1.json';
    }

    /** `<YYYYMMDD>-<sha7>-<profile>-<tier>.json` */
    public static function fileName(string $date, string $commit, string $profile, string $tier): string
    {
        return sprintf('%s-%s-%s-%s.json', $date, substr($commit, 0, 7), $profile, $tier);
    }

    /**
     * @param  array<string, mixed>  $result
     * @return list<string> human-readable violations, empty when the result is valid
     */
    public static function violations(array $result): array
    {
        $schema = json_decode((string) file_get_contents(self::schemaPath()), false, flags: JSON_THROW_ON_ERROR);
        $data = json_decode(json_encode($result, JSON_THROW_ON_ERROR), false, flags: JSON_THROW_ON_ERROR);

        if (! is_object($schema)) {
            throw new RuntimeException('Invalid result schema.');
        }
        $previous = error_reporting(error_reporting() & ~E_DEPRECATED);

        try {
            $outcome = (new Validator)->validate($data, $schema);
        } finally {
            error_reporting($previous);
        }

        if ($outcome->isValid()) {
            return [];
        }

        $errors = (new ErrorFormatter)->format($outcome->error() ?? throw new RuntimeException('Missing schema violation.'), false);
        $lines = [];

        foreach ($errors as $pointer => $messages) {
            foreach ((array) $messages as $message) {
                $lines[] = ($pointer === '' ? '/' : $pointer).': '.Values::string($message);
            }
        }

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $result
     *
     * @phpstan-assert Result $result
     */
    public static function assertValid(array $result): void
    {
        $violations = self::violations($result);

        if ($violations !== []) {
            throw new RuntimeException("Invalid bench result:\n".implode("\n", $violations));
        }
    }

    /** @param array<string, mixed> $result */
    public static function write(string $directory, string $name, array $result): string
    {
        self::assertValid($result);

        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException("Cannot create [{$directory}].");
        }

        $path = rtrim($directory, '/').'/'.$name;
        file_put_contents($path, json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");

        return $path;
    }

    /** @return array<string, mixed> */
    public static function read(string $path): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException("Bench result [{$path}] does not exist or is unreadable.");
        }
        $result = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($result)) {
            throw new RuntimeException("[{$path}] is not a JSON object.");
        }

        return self::normalize(Values::record($result));
    }

    /** Normalize the single known legacy outcome field in memory; historical files stay byte-for-byte intact.
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    public static function normalize(array $result): array
    {
        if ((($profile = is_array($result['profile'] ?? null) ? $result['profile'] : [])['id'] ?? null) === 'D-SWEEP' && is_array($profile['params'] ?? null) && array_key_exists('pending_after_last_rep', $profile['params'])) {
            $pending = Values::integer($profile['params']['pending_after_last_rep']);
            $result['outcome'] ??= ['command_exit' => null, 'pending' => $pending, 'cleanup_status' => $pending > 0 ? 'failed' : 'unknown'];
            unset($profile['params']['pending_after_last_rep']);
            $result['profile'] = $profile;
        }

        return $result;
    }

    /** @param array<string, mixed> $result
     * @return array<string, mixed>|null
     */
    public static function cleanup(array $result): ?array
    {
        $result = self::normalize($result);
        $outcomes = array_column(is_array($result['reps'] ?? null) ? $result['reps'] : [], 'outcome');

        if (isset($result['outcome'])) {
            $outcomes[] = $result['outcome'];
        }
        foreach ($outcomes as $outcome) {
            $outcome = Values::record($outcome);

            if (($outcome['command_exit'] ?? null) !== 0 || ($outcome['pending'] ?? -1) !== 0
                || ($outcome['cleanup_status'] ?? '') !== 'healthy' || ($outcome['remaining_keys'] ?? []) !== []) {
                return [...$outcome, 'cleanup_status' => 'failed'];
            }
        }

        if ((is_array($result['profile'] ?? null) ? ($result['profile']['id'] ?? null) : null) === 'D-SWEEP' && count($outcomes) !== count(is_array($result['reps'] ?? null) ? $result['reps'] : [])) {
            return ['command_exit' => null, 'pending' => null, 'cleanup_status' => 'unknown'];
        }

        return $outcomes === [] ? null : Values::record(end($outcomes));
    }
}
