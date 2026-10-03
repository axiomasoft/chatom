<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Operations\Pipeline\OperationContext;

/**
 * Operations::run() is public, so the principal named inside a command must be the actor the operation runs as.
 * Every forum Authorize stage starts here, which keeps the grant checks below it about one and the same person.
 */
final readonly class ForumActorGuard
{
    public function __construct(private ActorDirectory $actors) {}

    /** @throws ActionNotAllowedException */
    public function assertActsAs(OperationContext $context, Actor $principal): void
    {
        if (! $this->actors->refOf($principal)->equals($context->actor())) {
            throw ActionNotAllowedException::forMessage('The command actor is not the operation actor.');
        }
    }

    /** @throws ActionNotAllowedException */
    public function assertAllowed(bool $allowed): void
    {
        if (! $allowed) {
            throw ActionNotAllowedException::forMessage('This action is unauthorized.');
        }
    }
}
