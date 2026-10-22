<?php

declare(strict_types=1);

namespace Acme\Demo;

final class Widget
{
    public const int VERSION = 1;

    public function __construct(public readonly string $name, private int $secret = 0) {}

    public function make(string $kind = 'basic', ?int $size = null): self
    {
        return $this;
    }

    public static function defaults(): array
    {
        return [];
    }
}
