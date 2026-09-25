<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Performance;

use InvalidArgumentException;

/**
 * Archived LOAD/LG relative formula, applied only after a measured series exists
 * (D25): ceiling = ceil(median × 1.5). Absolute millisecond caps are not invented.
 */
final class QueryBudget
{
    /**
     * @param  list<int|float>  $samples
     */
    public static function ceiling(array $samples): int
    {
        if ($samples === []) {
            throw new InvalidArgumentException('QueryBudget requires a non-empty series.');
        }

        $sorted = $samples;
        sort($sorted);
        $count = count($sorted);
        $middle = intdiv($count, 2);
        $median = $count % 2 === 1
            ? (float) $sorted[$middle]
            : ((float) $sorted[$middle - 1] + (float) $sorted[$middle]) / 2;

        return max(1, (int) ceil($median * 1.5));
    }
}
