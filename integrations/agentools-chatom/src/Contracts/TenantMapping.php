<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Contracts;

use AgenToolsPlatform\Core\Security\ExecutionContext;

/** Explicit host compatibility boundary. Native envelopes/source keys are never rewritten. */
interface TenantMapping
{
    public function matches(?string $nativeTenant, ExecutionContext $context): bool;
}
