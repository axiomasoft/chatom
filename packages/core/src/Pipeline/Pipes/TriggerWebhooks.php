<?php

declare(strict_types=1);

namespace Chatom\Pipeline\Pipes;

use Chatom\Contracts\Messages\MessagePipe;
use Chatom\Contracts\Webhooks\OutboundEventSink;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Enums\Webhooks\WebhookEvent;
use Chatom\Pipeline\SendContext;
use Closure;

/**
 * Pipe 9 — side-effect, AFTER the boundary. Stages a MessageCreated event in the
 * transactional outbox via WebhookDispatcher (the relay delivers it — Unit 10).
 * Idempotent by event_id, so a retried send never doubles the outbox row.
 */
final readonly class TriggerWebhooks implements MessagePipe
{
    public function __construct(
        private OutboundEventSink $webhooks,
        private SendContext $context,
    ) {}

    public function handle(SendMessageData $data, Closure $next): mixed
    {
        if ($this->context->hasMessage()) {
            $message = $this->context->message();
            $eventId = 'message.created:'.$message->getKey();
            $this->context->setDeliveryIntentId($eventId);

            $this->webhooks->dispatch(
                event: WebhookEvent::MessageCreated,
                payload: [
                    'event_id' => $eventId,
                    'message_id' => (string) $message->getKey(),
                    'channel_id' => $data->channelId,
                    'sender_id' => (string) $data->sender->getChatomId(),
                    'type' => $message->type->value,
                    'body' => $message->body,
                    '__resource_revision' => (int) $message->getAttribute('revision'),
                    '__channel_position' => (int) $message->getAttribute('position'),
                ],
                panel: $data->panel,
            );
        }

        return $next($data);
    }
}
