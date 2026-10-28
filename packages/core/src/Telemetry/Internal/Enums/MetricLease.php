<?php

declare(strict_types=1);

namespace Chatom\Telemetry\Internal\Enums;

/** Lease observation. The lease token itself is never a label or a trace field. */
enum MetricLease: string
{
    case None = 'none';
    case Active = 'active';
    case Expired = 'expired';

    public static function fromLease(string $raw): self
    {
        return self::tryFrom($raw) ?? self::None;
    }
}
