<?php

declare(strict_types=1);

namespace Chatom\Members\Internal\Pipeline;

use Chatom\Members\Internal\Data\MembershipTransitionContext;

final readonly class LockedMembership
{
    public function __construct(public MembershipTransitionContext $context) {}
}
