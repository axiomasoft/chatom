<?php

declare(strict_types=1);

namespace Fixture\Data;

final readonly class HoldsChild
{
    public function __construct(public MutableChild $child) {}
}
