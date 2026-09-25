<?php

declare(strict_types=1);

namespace Chatom\Delivery;

use Chatom\Contracts\Webhooks\OutboundEventSink;
use Chatom\Enums\Webhooks\WebhookEvent;
use Chatom\Services\Webhooks\WebhookDispatcher;

/**
 * Adapts the moved dispatcher onto the engine sink so the send pipe stays in core.
 */
final class DispatchingOutboundSink implements OutboundEventSink
{
    public function __construct(private WebhookDispatcher $dispatcher) {}

    public function dispatch(WebhookEvent $event, array $payload, ?string $panel = null): void
    {
        $this->dispatcher->dispatch($event, $payload, $panel);
    }
}
