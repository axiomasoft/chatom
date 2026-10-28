<?php

declare(strict_types=1);

namespace Fixture\Events;

final readonly class LooseValue
{
    public function __construct(public string $name) {}
}
