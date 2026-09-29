<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline\Facts;

final readonly class TransitionOutcome
{
    public function __construct(public object $result) {}
}
