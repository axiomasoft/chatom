<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Operations\Internal\Data\MessageTransitionContext;

final readonly class LockedMessageMutation
{
    public function __construct(public MessageTransitionContext $context) {}
}
