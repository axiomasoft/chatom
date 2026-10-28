<?php

declare(strict_types=1);

namespace Fixture\Data;

use Illuminate\Container\Container;

final readonly class StaticContainer
{
    public function __construct()
    {
        Container::getInstance();
    }
}
