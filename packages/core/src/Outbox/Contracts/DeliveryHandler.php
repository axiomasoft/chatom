<?php

declare(strict_types=1);

namespace Chatom\Outbox\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Outbox\Data\DeliveryRecord;
use Chatom\Outbox\Data\DeliveryResult;

/**
 * Runtime-only transport: resolve current authorized secrets here, never persist credentials.
 * Execution is at least once; use the record's stable idempotency key at the destination.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface DeliveryHandler
{
    public function deliver(DeliveryRecord $delivery): DeliveryResult;
}
