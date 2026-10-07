<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Support;

use Stringable;
use TypeError;
use UnexpectedValueException;

/** Narrow driver values before the scalar coercion used by persisted identifiers. */
final class StoredValue
{
    public static function string(mixed $value): string
    {
        if ($value === null || is_scalar($value) || $value instanceof Stringable) {
            return (string) $value;
        }

        throw new UnexpectedValueException('Expected a scalar storage value.');
    }

    public static function key(mixed $value): int|string
    {
        if (is_int($value) || is_string($value)) {
            return $value;
        }

        throw new TypeError('Expected an integer or string model key.');
    }

    public static function integer(mixed $value): int
    {
        if ($value === null || is_scalar($value)) {
            return (int) $value;
        }

        throw new UnexpectedValueException('Expected a scalar storage value.');
    }
}
