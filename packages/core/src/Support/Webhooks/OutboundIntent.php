<?php

declare(strict_types=1);

namespace Chatom\Support\Webhooks;

use Chatom\Contracts\Webhooks\OutboundEventSink;
use Chatom\Enums\Webhooks\WebhookEvent;
use Chatom\Panels\Panel;

/** Stages a core event through the optional delivery contract. */
final class OutboundIntent
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public static function stage(Panel $panel, WebhookEvent $event, string $eventId, array $payload, ?string $topic = null, ?int $resourceRevision = null, ?int $channelPosition = null): void
    {
        $payload['event_id'] = $eventId;

        if ($topic !== null) {
            $payload['channel_id'] ??= $topic;
        }

        if ($resourceRevision !== null) {
            $payload['__resource_revision'] = $resourceRevision;
        }

        if ($channelPosition !== null) {
            $payload['__channel_position'] = $channelPosition;
        }

        app(OutboundEventSink::class)->dispatch($event, $payload, $panel->getId());
    }
}
