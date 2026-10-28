<?php

declare(strict_types=1);

namespace Chatom\Audit\Data;

final readonly class UnsafeRecord
{
    public function __construct(public string $outcome) {}

    public static function forActor(): self
    {
        resolve(self::class);

        return new self('no');
    }
}
