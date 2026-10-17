<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Pipeline\Facts;

/** Blackboard fact: whether a subscription row existed and was removed. */
final readonly class SubscriptionDeleted
{
    public function __construct(public bool $deleted) {}
}
