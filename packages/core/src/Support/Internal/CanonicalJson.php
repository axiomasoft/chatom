<?php

declare(strict_types=1);

namespace Chatom\Support\Internal;

use Packman\Attributes\Internal;

/**
 * A decoded JSON value with every object's keys sorted, lists kept in order. MySQL's JSON type stores object keys in
 * its own order, so two documents are the same when their canonical forms are identical.
 */
#[Internal]
final class CanonicalJson
{
    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    public static function of(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::of($item);
            }
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
