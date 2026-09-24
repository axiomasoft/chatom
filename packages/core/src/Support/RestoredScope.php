<?php

declare(strict_types=1);

namespace Chatom\Support;

use Chatom\Contracts\Chatable;
use Chatom\Panels\Panel;

/**
 * Authoritative panel and actor reloaded from a serialized ScopeIdentity on a
 * worker (P03.4). Never holds Request, Container, or the original live models.
 */
final readonly class RestoredScope
{
    public function __construct(
        public ScopeIdentity $identity,
        public Panel $panel,
        public Chatable $actor,
    ) {}
}
