<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Tenancy;

use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\TenantKey;

/** A fake host tenancy library: the test switches the current tenant as a worker or a request would. */
final class SwitchableTenantContext implements TenantContext
{
    public static ?string $tenant = null;

    public static function switchTo(?string $tenant): void
    {
        self::$tenant = $tenant;
    }

    public function current(): ?TenantKey
    {
        return self::$tenant === null ? null : TenantKey::from(self::$tenant);
    }
}
