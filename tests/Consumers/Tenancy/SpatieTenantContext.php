<?php

declare(strict_types=1);

namespace Chatom\Tests\Consumers\Tenancy;

use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\TenantKey;
use Spatie\Multitenancy\Models\Tenant;

/**
 * Recipe (docs/advanced/tenancy.md): spatie/laravel-multitenancy v4. The library makes the tenant current for the
 * request and, for tenant-aware jobs, before handle(); chatom only reads it. Copy into the host as app code.
 */
final readonly class SpatieTenantContext implements TenantContext
{
    public function current(): ?TenantKey
    {
        $tenant = Tenant::current();

        return $tenant === null ? null : TenantKey::from((string) $tenant->getKey());
    }
}
