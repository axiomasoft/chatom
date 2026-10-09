<?php

declare(strict_types=1);

namespace Chatom\Support\Internal;

use Chatom\Schema\Enums\IdStrategy;
use Illuminate\Support\Str;

/**
 * Whether a lookup value can be a primary key of an id strategy. PostgreSQL rejects a malformed uuid or integer with a
 * driver error instead of "no row", so a lookup by a value that cannot exist is answered without querying.
 */
final class KeyShape
{
    public static function accepts(string $strategy, string $id): bool
    {
        return match (IdStrategy::from($strategy)) {
            IdStrategy::Uuid7 => Str::isUuid($id),
            IdStrategy::Ulid => Str::isUlid($id),
            IdStrategy::Bigint => self::isBigint($id),
        };
    }

    private static function isBigint(string $id): bool
    {
        if (preg_match('/\A[0-9]+\z/', $id) !== 1) {
            return false;
        }

        // Compare decimal strings so neither an overflowing cast nor leading zeros alter the bound.
        $digits = ltrim($id, '0');

        return strlen($digits) < 19 || (strlen($digits) === 19 && strcmp($digits, '9223372036854775807') <= 0);
    }
}
