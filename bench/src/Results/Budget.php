<?php

declare(strict_types=1);

namespace Chatom\Bench\Results;

use InvalidArgumentException;

/**
 * The query-count ceiling formula of the performance suite (`ceil(median × 1.5)`), repeated here because bench code
 * must not depend on the test namespace; a unit test pins both to the same answer.
 */
final class Budget
{
    /** @param  list<int|float>  $samples  non-empty */
    public static function ceiling(array $samples): int
    {
        if ($samples === []) {
            throw new InvalidArgumentException('Budget requires a non-empty series.');
        }

        return max(1, (int) ceil(Percentiles::median($samples) * 1.5));
    }
}
