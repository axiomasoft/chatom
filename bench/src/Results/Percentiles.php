<?php

declare(strict_types=1);

namespace Chatom\Bench\Results;

use InvalidArgumentException;

/** One percentile definition for every driver: nearest-rank over the raw samples. */
final class Percentiles
{
    /**
     * The `ceil(p/100 × n)`-th element of the sorted samples.
     *
     * @param  list<int|float>  $values  non-empty
     */
    public static function of(array $values, float $p): float
    {
        if ($values === []) {
            throw new InvalidArgumentException('Percentiles require a non-empty series.');
        }

        sort($values);
        $rank = max(1, (int) ceil($p / 100 * count($values)));

        return (float) $values[$rank - 1];
    }

    /** @param  list<int|float>  $values  non-empty */
    public static function median(array $values): float
    {
        if ($values === []) {
            throw new InvalidArgumentException('Median requires a non-empty series.');
        }

        sort($values);
        $count = count($values);
        $middle = intdiv($count, 2);

        return $count % 2 === 1
            ? (float) $values[$middle]
            : ((float) $values[$middle - 1] + (float) $values[$middle]) / 2;
    }
}
