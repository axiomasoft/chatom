<?php

declare(strict_types=1);

namespace Chatom\Spaces\Concerns;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\TenantKey;
use Chatom\Spaces\Exceptions\TenantContextMismatchException;

/**
 * A queued job keeps the tenant it was dispatched in and refuses to run in another one (D15, D27). Call
 * captureTenantContext() in the constructor and verifyTenantContext() first in handle(), before any read: by then the
 * host tenancy library has restored the tenant of the job, so a mismatch or a missing tenant fails closed.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
trait CapturesTenantContext
{
    /** The tenant the job was dispatched in; null for the central context. */
    public ?string $chatomTenant = null;

    protected function captureTenantContext(): void
    {
        $this->chatomTenant = resolve(TenantContext::class)->current()?->value;
    }

    /** @throws TenantContextMismatchException */
    protected function verifyTenantContext(): void
    {
        $current = resolve(TenantContext::class)->current();

        if ($current?->value !== $this->chatomTenant) {
            throw TenantContextMismatchException::between(
                $this->chatomTenant === null ? null : TenantKey::from($this->chatomTenant),
                $current,
            );
        }
    }
}
