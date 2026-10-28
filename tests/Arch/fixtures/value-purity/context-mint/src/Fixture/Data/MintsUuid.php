<?php

declare(strict_types=1);

namespace Fixture\Data;

use Illuminate\Support\Str;

final readonly class MintsUuid
{
    public function __construct(public string $id) {}

    public static function make(): self
    {
        return new self((string) Str::uuid7());
    }
}
