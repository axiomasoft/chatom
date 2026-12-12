<?php

declare(strict_types=1);

namespace Chatom\Http\Internal\Requests;

use Closure;
use Packman\Attributes\Internal;

#[Internal]
final class BoundedJsonPayload
{
    public const int DEFAULT_MAX_BYTES = 65536;

    public const int DEFAULT_MAX_DEPTH = 16;

    /** @return Closure(string, mixed, Closure(string): void): void */
    public static function rule(int $maxBytes = self::DEFAULT_MAX_BYTES, int $maxDepth = self::DEFAULT_MAX_DEPTH): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($maxBytes, $maxDepth): void {
            if ($value === null) {
                return;
            }

            if (is_array($value) && self::exceedsDepth($value, $maxDepth)) {
                $fail("The {$attribute} payload exceeds the maximum nesting depth of {$maxDepth}.");

                return;
            }

            $encoded = json_encode($value);

            if ($encoded === false) {
                $fail("The {$attribute} payload must be valid JSON.");

                return;
            }

            if (strlen($encoded) > $maxBytes) {
                $fail("The {$attribute} payload may not exceed {$maxBytes} bytes.");
            }
        };
    }

    /** @param array<array-key, mixed> $value */
    private static function exceedsDepth(array $value, int $maxDepth, int $current = 1): bool
    {
        if ($current > $maxDepth) {
            return true;
        }

        foreach ($value as $item) {
            if (is_array($item) && self::exceedsDepth($item, $maxDepth, $current + 1)) {
                return true;
            }
        }

        return false;
    }
}
