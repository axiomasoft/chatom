<?php

declare(strict_types=1);

namespace Fixture\Data;

final readonly class Resolves
{
    public function __construct()
    {
        resolve(self::class);
    }
}
