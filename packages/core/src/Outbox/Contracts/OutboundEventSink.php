<?php

declare(strict_types=1);

namespace Chatom\Outbox\Contracts;

use Chatom\Outbox\Enums\OutboxEvent;

/** Stages one domain event atomically inside the panel transaction. */
interface OutboundEventSink
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function dispatch(OutboxEvent $event, array $payload, ?string $panel = null): void;
}
