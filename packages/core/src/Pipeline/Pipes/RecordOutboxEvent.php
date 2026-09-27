<?php

declare(strict_types=1);

namespace Chatom\Pipeline\Pipes;

use Chatom\Contracts\Messages\MessagePipe;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Outbox\Contracts\OutboundEventSink;
use Chatom\Outbox\OutboxEvent;
use Chatom\Pipeline\SendContext;
use Closure;

/**
 * Pipe 9 — side-effect, AFTER the boundary. Stages a MessageCreated event in the
 * transactional outbox via OutboxWriter (the relay delivers it — Unit 10).
 * Idempotent by event_id, so a retried send never doubles the outbox row.
 */
final readonly class RecordOutboxEvent implements MessagePipe
{
    public function __construct(
        private OutboundEventSink $outbox,
        private SendContext $context,
    ) {}

    public function handle(SendMessageData $data, Closure $next): mixed
    {
        if ($this->context->hasMessage()) {
            $message = $this->context->message();
            $eventId = 'message.created:'.$message->getKey();
            $this->context->setDeliveryIntentId($eventId);

            $this->outbox->dispatch(
                event: OutboxEvent::MessageCreated,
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
