<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Contracts;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Language-neutral wire normalization shared with the TypeScript client fixtures (P02.4).
 */
final class WireNormalizer
{
    /** @var list<string> */
    private const DROP_KEYS = ['noise', 'trace_id', 'unknown_field'];

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function normalize(array $payload): array
    {
        $normalized = self::normalizeValue($payload);

        if (! is_array($normalized)) {
            throw new InvalidArgumentException('Fixture root must normalize to an array.');
        }

        /** @var array<string, mixed> $normalized */
        return $normalized;
    }

    private static function normalizeValue(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        if (is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }

        if (is_string($value)) {
            if (self::looksLikeTimestamp($value)) {
                return self::normalizeTimestamp($value);
            }

            return $value;
        }

        if (! is_array($value)) {
            throw new InvalidArgumentException('Unsupported fixture value: '.get_debug_type($value));
        }

        if (array_is_list($value)) {
            return array_map(self::normalizeValue(...), $value);
        }

        $allowed = self::allowedKeys($value);
        $out = [];

        foreach ($allowed as $key) {
            if (! array_key_exists($key, $value)) {
                continue;
            }

            $child = $value[$key];

            if ($child === null && self::omitNull($key)) {
                continue;
            }

            if (is_int($child) && self::stringifyIdentifier($key)) {
                $child = (string) $child;
            }

            $out[$key] = self::normalizeValue($child);
        }

        ksort($out);

        return $out;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private static function allowedKeys(array $payload): array
    {
        $keys = array_values(array_diff(array_keys($payload), self::DROP_KEYS));
        sort($keys);

        return $keys;
    }

    private static function omitNull(string $key): bool
    {
        return ! in_array($key, ['reason', 'cursor', 'prev_cursor'], true);
    }

    private static function stringifyIdentifier(string $key): bool
    {
        return $key === 'id' || str_ends_with($key, '_id');
    }

    private static function looksLikeTimestamp(string $value): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}T/', $value) === 1;
    }

    private static function normalizeTimestamp(string $value): string
    {
        $dt = new DateTimeImmutable($value);
        $utc = $dt->setTimezone(new DateTimeZone('UTC'));

        return $utc->format('Y-m-d\TH:i:s\Z');
    }
}
