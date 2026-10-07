<?php

declare(strict_types=1);

namespace Chatom\Bench\Results;

use Stringable;
use UnexpectedValueException;

/** Validates bench CLI and captured values without requiring a product autoloader. */
final class Values
{
    /** @template T
     * @param  T  $default
     * @return string|T
     */
    public static function environment(string $key, mixed $default): mixed
    {
        $value = getenv($key);

        return (bool) $value ? $value : $default;
    }

    /** @return array<string, int> */
    public static function integers(mixed $value): array
    {
        $result = [];
        foreach (self::record($value) as $key => $count) {
            $result[$key] = self::integer($count);
        }

        return $result;
    }

    public static function string(mixed $value): string
    {
        if ($value === null || is_scalar($value) || $value instanceof Stringable) {
            return (string) $value;
        }

        throw new UnexpectedValueException('Expected a scalar or stringable value, got '.get_debug_type($value).'.');
    }

    public static function integer(mixed $value): int
    {
        if ($value === null || is_scalar($value)) {
            return (int) $value;
        }

        throw new UnexpectedValueException('Expected a scalar integer value, got '.get_debug_type($value).'.');
    }

    /** @return array<string, mixed> */
    public static function record(mixed $value): array
    {
        if (! is_array($value)) {
            throw new UnexpectedValueException('Expected a record, got '.get_debug_type($value).'.');
        }

        $record = [];
        foreach ($value as $key => $item) {
            $record[(string) $key] = $item;
        }

        return $record;
    }

    /** @return list<string> */
    public static function strings(mixed $value): array
    {
        return array_map(self::string(...), array_values((array) $value));
    }
}
