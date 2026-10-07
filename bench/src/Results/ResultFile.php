<?php

declare(strict_types=1);

namespace Chatom\Bench\Results;

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use RuntimeException;

/** Result format v1 (`urn:chatom:bench:result:1`): file naming, validation against `bench/schema/result.v1.json`, IO. */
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
        $outcome = (new Validator)->validate($data, $schema);

        if ($outcome->isValid()) {
            return [];
        }

        $errors = (new ErrorFormatter)->format($outcome->error(), false);
        $lines = [];

        foreach ($errors as $pointer => $messages) {
            foreach ((array) $messages as $message) {
                $lines[] = ($pointer === '' ? '/' : $pointer).': '.$message;
            }
        }

        return $lines;
    }

    /** @param array<string, mixed> $result */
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

        return self::normalize($result);
    }

    /** Normalize the single known legacy outcome field in memory; historical files stay byte-for-byte intact.
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    public static function normalize(array $result): array
    {
        if (($result['profile']['id'] ?? null) === 'D-SWEEP' && array_key_exists('pending_after_last_rep', $result['profile']['params'])) {
            $pending = $result['profile']['params']['pending_after_last_rep'];
            $result['outcome'] ??= ['command_exit' => null, 'pending' => $pending, 'cleanup_status' => $pending > 0 ? 'failed' : 'unknown'];
            unset($result['profile']['params']['pending_after_last_rep']);
        }

        return $result;
    }

    /** @param array<string, mixed> $result
     * @return array<string, mixed>|null
     */
    public static function cleanup(array $result): ?array
    {
        $result = self::normalize($result);
        $outcomes = array_column($result['reps'] ?? [], 'outcome');

        if (isset($result['outcome'])) {
            $outcomes[] = $result['outcome'];
        }
        foreach ($outcomes as $outcome) {
            if (($outcome['command_exit'] ?? null) !== 0 || ($outcome['pending'] ?? -1) !== 0
                || ($outcome['cleanup_status'] ?? '') !== 'healthy' || ($outcome['remaining_keys'] ?? []) !== []) {
                return [...$outcome, 'cleanup_status' => 'failed'];
            }
        }

        if (($result['profile']['id'] ?? null) === 'D-SWEEP' && count($outcomes) !== count($result['reps'] ?? [])) {
            return ['command_exit' => null, 'pending' => null, 'cleanup_status' => 'unknown'];
        }

        return $outcomes === [] ? null : end($outcomes);
    }
}
