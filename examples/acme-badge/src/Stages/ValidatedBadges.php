<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Stages;

final readonly class ValidatedBadges
{
    /** @param array<string, string> $titles node instance id => title */
    public function __construct(public array $titles) {}
}
