<?php

declare(strict_types=1);

namespace Chatom\Spaces\Internal;

use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\TenantKey;

/** No tenancy: every request and job runs in the central context. */
final readonly class NullTenantContext implements TenantContext
{
    public function current(): ?TenantKey
    {
        return null;
    }
}
