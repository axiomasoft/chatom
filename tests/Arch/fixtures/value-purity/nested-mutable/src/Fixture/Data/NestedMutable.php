<?php

declare(strict_types=1);

namespace Fixture\Data;

final readonly class NestedMutable
{
    /** @param array<string, mixed> $data */
    public function __construct(public array $data) {}
}
