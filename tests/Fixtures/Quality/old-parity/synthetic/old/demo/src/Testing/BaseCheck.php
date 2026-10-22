<?php

declare(strict_types=1);

namespace Acme\Demo\Testing;

abstract class BaseCheck
{
    protected function fixture(string $name): string
    {
        return $name;
    }
}
