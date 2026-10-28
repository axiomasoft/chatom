<?php

declare(strict_types=1);

namespace Fixture\Data;

final readonly class ReadsConfig
{
    public string $name;

    public function __construct()
    {
        $this->name = (string) config('app.name');
    }
}
