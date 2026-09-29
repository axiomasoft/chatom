<?php

declare(strict_types=1);

namespace Chatom\Spaces\Internal\Data;

use Chatom\Actors\Contracts\Actor;
use Chatom\Spaces\Space;

/**
 * Authoritative space and actor reloaded from a serialized ScopeIdentity on a
 * worker (P03.4). Never holds Request, Container, or the original live models.
 */
final readonly class RestoredScope
{
    public function __construct(
        public ScopeIdentity $identity,
        public Space $space,
        public Actor $actor,
    ) {}
}
