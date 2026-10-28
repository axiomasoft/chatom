<?php

declare(strict_types=1);

namespace Fixture\Data;

use ArrayObject;

final readonly class MutableChild
{
    /** @param ArrayObject<string, string> $items */
    public function __construct(public ArrayObject $items) {}
}
