<?php

declare(strict_types=1);

namespace Fixture\Data;

use DateTimeImmutable;

final readonly class PureScalar
{
    public function __construct(
        public string $name,
        public int $count,
        public bool $on,
        public Kind $kind,
        public DateTimeImmutable $at,
    ) {}

    public static function of(string $name): self
    {
        return new self($name, 1, true, Kind::Ok, new DateTimeImmutable('2026-01-01T00:00:00Z'));
    }
}
