<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Contracts;

use AgenToolsPlatform\Core\Security\ExecutionContext;

/**
 * Explicit host compatibility and tenant canonicalization boundary.
 *
 * Native envelopes/source keys are never rewritten implicitly; hosts supply canonical
 * tenant parsing (e.g. `<namespace>:<uuid>`) and equivalence checks through this port.
 */
interface TenantMapping
{
    public function matches(?string $nativeTenant, ExecutionContext $context): bool;

    /**
     * Parse and normalize a raw or legacy host tenant identifier into its canonical key form.
     */
    public function parseCanonical(string $rawTenant): string;
}
