<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Bridge;

use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\SpaceId;

final readonly class BridgeScope
{
    public function __construct(private SpaceDefinitions $spaces, private TenantContext $tenants) {}

    public function tenant(): ?string
    {
        return $this->tenants->current()?->value;
    }

    public function canonical(SpaceId $origin): SpaceId
    {
        $seen = [];
        while (($alias = $this->spaces->get($origin)->aliasOfId()) !== null) {
            if (isset($seen[$origin->value])) {
                throw new BridgeFailure('SPACE_ALIAS_CYCLE');
            }
            $seen[$origin->value] = true;
            $origin = SpaceId::from($alias);
        }

        return $origin;
    }

    public function assert(?string $tenant, SpaceId $origin, SpaceId $canonical): void
    {
        if ($tenant !== $this->tenant() || $this->canonical($origin)->value !== $canonical->value) {
            throw new BridgeFailure('BRIDGE_SCOPE_CHANGED');
        }
    }
}
