<?php

declare(strict_types=1);

namespace Chatom\Telemetry\Internal\Enums;

use Packman\Attributes\Internal;

/** Closed delivery-state label. The legacy `delivered` status normalizes to succeeded. */
#[Internal]
enum MetricDeliveryStatus: string
{
    case Pending = 'pending';
    case Leased = 'leased';
    case Succeeded = 'succeeded';
    case Cancelled = 'cancelled';
    case Dead = 'dead';
    case Other = 'other';

    public static function fromStatus(string $raw): self
    {
        return match ($raw) {
            'delivered' => self::Succeeded,
            'pending', 'leased', 'succeeded', 'cancelled', 'dead' => self::from($raw),
            default => self::Other,
        };
    }
}
