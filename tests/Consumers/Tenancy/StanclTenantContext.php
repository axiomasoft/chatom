<?php

declare(strict_types=1);

namespace Chatom\Tests\Consumers\Tenancy;

use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\TenantKey;

/**
 * Recipe (docs/advanced/tenancy.md): stancl/tenancy v4. The library initializes the tenant for the request and, with
 * its queue bootstrapper, for each job before handle(); chatom only reads it. Copy into the host as app code.
 */
final readonly class StanclTenantContext implements TenantContext
{
    public function current(): ?TenantKey
    {
        if (! function_exists('tenancy') || ! tenancy()->initialized) {
            return null;
        }

        return TenantKey::from((string) tenant()->getTenantKey());
    }
}
