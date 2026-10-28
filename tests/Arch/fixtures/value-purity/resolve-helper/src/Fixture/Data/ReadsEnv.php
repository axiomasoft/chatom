<?php

declare(strict_types=1);

namespace Fixture\Data;

final readonly class ReadsEnv
{
    public static function fromEnv(): self
    {
        env('APP_KEY');

        return new self;
    }
}
