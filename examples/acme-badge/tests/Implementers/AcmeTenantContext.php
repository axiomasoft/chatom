<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Tests\Implementers;

use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\TenantKey;

/** The host's tenancy library as chatom sees it: a tenant the test initializes, never switched by chatom. */
final class AcmeTenantContext implements TenantContext
{
    public static ?string $tenant = null;

    public function current(): ?TenantKey
    {
        return self::$tenant === null ? null : TenantKey::from(self::$tenant);
    }
}
