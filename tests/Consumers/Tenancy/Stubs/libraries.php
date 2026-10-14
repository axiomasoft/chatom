<?php

declare(strict_types=1);

/*
 * API-shaped stand-ins for stancl/tenancy and spatie/laravel-multitenancy, which are not chatom dependencies (not
 * even dev ones). They carry only what the recipes call: stancl's tenancy()->initialized and tenant()->getTenantKey(),
 * spatie's Tenant::current()->getKey(). A real library, when installed, wins: every stand-in is guarded.
 */

namespace Spatie\Multitenancy\Models {
    if (! class_exists(Tenant::class)) {
        final class Tenant
        {
            public static ?self $current = null;

            public function __construct(private readonly string $key) {}

            public static function current(): ?self
            {
                return self::$current;
            }

            public function getKey(): string
            {
                return $this->key;
            }
        }
    }
}

namespace {
    if (! function_exists('tenancy')) {
        function tenancy(): stdClass
        {
            return $GLOBALS['chatom_stancl_tenancy'] ??= (object) ['initialized' => false, 'tenant' => null];
        }
    }

    if (! function_exists('tenant')) {
        function tenant(): ?object
        {
            $tenant = tenancy()->tenant;

            return $tenant === null ? null : new class($tenant)
            {
                public function __construct(private readonly string $key) {}

                public function getTenantKey(): string
                {
                    return $this->key;
                }
            };
        }
    }
}
