<?php

declare(strict_types=1);

namespace Acme\Demo\Internal;

final class Counter
{
    public function __construct(private int $start) {}

    public function next(int $step): int
    {
        return $this->start + $step;
    }
}
