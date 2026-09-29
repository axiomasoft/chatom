<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Messages\Contracts\MessagePipe;
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Pipeline\SendContext;
use Chatom\Outbox\Contracts\OutboundEventSink;
use Chatom\Outbox\Enums\OutboxEvent;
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

    public function handle(MessagePipeData $data, Closure $next): mixed
    {
        $data = SendMessageInput::fromPipe($data);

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
                space: $data->space,
            );
        }

        return $next($data);
    }
}
