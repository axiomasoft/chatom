<?php

declare(strict_types=1);

namespace Chatom\Bench\Direct;

use Chatom\Bench\Dataset\Tier;

/** Warm-up and measurement windows per tier (D26 §5): `ref` 30 s + 120 s, `ci` 5 s + 20 s, `mini` is for tests. */
final class Timing
{
    /** @return array{0: float, 1: float} warm-up and measurement seconds */
    public static function for(Tier $tier): array
    {
        return match ($tier->name) {
            'ref' => [30.0, 120.0],
            'ci' => [5.0, 20.0],
            default => [0.0, 2.0],
        };
    }
}
