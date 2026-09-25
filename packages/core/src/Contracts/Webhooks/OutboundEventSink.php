<?php

declare(strict_types=1);

namespace Chatom\Contracts\Webhooks;

use Chatom\Enums\Webhooks\WebhookEvent;

/**
 * Stages one domain event for later delivery. The engine calls this inside the
 * send transaction. The delivery package binds the outbox writer; the null sink
 * is the core-only default and does not throw on boot.
 */
interface OutboundEventSink
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function dispatch(WebhookEvent $event, array $payload, ?string $panel = null): void;
}
