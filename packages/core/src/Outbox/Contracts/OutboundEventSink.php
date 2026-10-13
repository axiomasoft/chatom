<?php

declare(strict_types=1);

namespace Chatom\Outbox\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Outbox\Enums\OutboxEvent;

/** Stages one domain event atomically inside the space transaction.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface OutboundEventSink
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function dispatch(OutboxEvent $event, array $payload, ?string $space = null): void;
}
