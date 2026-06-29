<?php

declare(strict_types=1);

namespace Chatom\Messages\Pipeline\Pipes;

use Chatom\Messages\MessagePipe;
use Chatom\Messages\Pipeline\SendContext;
use Chatom\Messages\SendMessageData;
use Chatom\Webhooks\Enums\WebhookEvent;
use Chatom\Webhooks\WebhookDispatcher;
use Closure;

/**
 * Pipe 9 — side-effect, AFTER the boundary. Stages a MessageCreated event in the
 * transactional outbox via WebhookDispatcher (the relay delivers it — Unit 10).
 * Idempotent by event_id, so a retried send never doubles the outbox row.
 */
final readonly class TriggerWebhooks implements MessagePipe
{
    public function __construct(
        private WebhookDispatcher $webhooks,
        private SendContext $context,
    ) {}

    public function handle(SendMessageData $data, Closure $next): mixed
    {
        if ($this->context->hasMessage()) {
            $message = $this->context->message();

            $this->webhooks->dispatch(
                event: WebhookEvent::MessageCreated,
                payload: [
                    'event_id' => "message.created:{$message->getKey()}",
                    'message_id' => (string) $message->getKey(),
                    'channel_id' => $data->channelId,
                    'sender_id' => (string) $data->sender->getChatomId(),
                    'type' => $message->type->value,
                    'body' => $message->body,
                ],
                panel: $data->panel,
            );
        }

        return $next($data);
    }
}
