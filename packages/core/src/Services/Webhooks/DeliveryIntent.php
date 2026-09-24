<?php

declare(strict_types=1);

namespace Chatom\Services\Webhooks;

use Chatom\Enums\Webhooks\WebhookEvent;
use Chatom\Panels\Panel;

/**
 * Stages one durable family inside the caller's panel transaction.
 */
final class DeliveryIntent
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public static function stage(Panel $panel, WebhookEvent $event, string $eventId, array $payload, ?string $topic = null): void
    {
        $payload['event_id'] = $eventId;

        app(EventIntentFanout::class)->stage(
            panel: $panel,
            event: $event->value,
            eventId: $eventId,
            payload: $payload,
            topic: $topic,
        );
    }
}
