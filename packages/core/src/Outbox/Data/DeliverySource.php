<?php

declare(strict_types=1);

namespace Chatom\Outbox\Data;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Outbox\Enums\DeliverySourceKind;
use InvalidArgumentException;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class DeliverySource
{
    public function __construct(public DeliverySourceKind $kind, public string $sourceId)
    {
        if ($sourceId === '' || strlen($sourceId) > 64 || preg_match('//u', $sourceId) !== 1) {
            throw new InvalidArgumentException('DELIVERY_SOURCE_INVALID');
        }
    }

    public static function event(string $eventId): self
    {
        return new self(DeliverySourceKind::Event, $eventId);
    }

    public static function audit(string $auditId): self
    {
        return new self(DeliverySourceKind::Audit, $auditId);
    }
}
