<?php

declare(strict_types=1);

namespace Chatom\Support\Webhooks;

use Chatom\Contracts\Webhooks\OutboundEventSink;
use Chatom\Enums\Webhooks\WebhookEvent;

/**
 * Core-only delivery slot. Installing chatom-delivery replaces this binding.
 */
final class NullOutboundEventSink implements OutboundEventSink
{
    public function dispatch(WebhookEvent $event, array $payload, ?string $panel = null): void {}
}
