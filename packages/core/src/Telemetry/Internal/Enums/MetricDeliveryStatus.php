<?php

declare(strict_types=1);

namespace Chatom\Telemetry\Internal\Enums;

/** Closed delivery-state label. `delivered` is the webhook alias of succeeded. */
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
