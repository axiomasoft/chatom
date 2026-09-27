<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Enums;

/**
 * Who an endpoint may receive events for. Storage is the panel's own connection.
 * Trusted-global requires a finite panel allowlist on that destination revision.
 */
enum DeliveryScope: string
{
    case Storage = 'storage';
    case Panel = 'panel';
    case TrustedGlobal = 'trusted_global';
}
