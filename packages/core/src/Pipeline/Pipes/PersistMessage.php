<?php

declare(strict_types=1);

namespace Chatom\Pipeline\Pipes;

use Chatom\Contracts\MessagePipe;
use Chatom\Contracts\MessageRepository;
use Chatom\Data\SendMessageData;
use Chatom\Enums\MessageStatus;
use Chatom\Models\Message;
use Chatom\Pipeline\SendContext;
use Closure;

/**
 * Pipe 7 — THE BOUNDARY. Persists the message via MessageRepository::create with
 * status = Sent ("accepted by server") and records it on the per-send context.
 * Everything before this pipe is synchronous and may reject the send; everything
 * after is a side-effect on an already-stored message.
 *
 * The pipeline payload stays the SendMessageData command; the persisted Message
 * is published through SendContext so the post-boundary pipes and MessageService
 * can read it without changing the MessagePipe param type.
 *
 * Idempotency (F7): if the command carries a client_message_id and a message
 * already exists for (channel, client_message_id), the original is reused and no
 * duplicate is written — a safely retryable send.
 */
final readonly class PersistMessage implements MessagePipe
{
    public function __construct(
        private MessageRepository $messages,
        private SendContext $context,
    ) {}

    public function handle(SendMessageData $data, Closure $next): mixed
    {
        $this->context->setMessage($this->persist(data: $data));

        return $next($data);
    }

    private function persist(SendMessageData $data): Message
    {
        $existing = $this->existing(data: $data);

        if ($existing !== null) {
            return $existing;
        }

        return $this->messages->create(
            attributes: [
                'channel_id' => $data->channelId,
                'sender_id' => $data->sender->getChatomId(),
                'type' => $data->type,
                'body' => $data->body,
                'status' => MessageStatus::Sent,
                'reply_to_id' => $data->replyToId,
                'parent_id' => $data->parentId,
                'client_message_id' => $data->clientMessageId,
                'silent' => $data->silent,
                'extra_data' => $data->extraData === [] ? null : $data->extraData,
            ],
            panel: $data->panel,
        );
    }

    /**
     * The already-persisted message for this command's client_message_id, or null
     * when this is a first send (or the caller supplied no idempotency key).
     */
    private function existing(SendMessageData $data): ?Message
    {
        if ($data->clientMessageId === null) {
            return null;
        }

        return $this->messages->findByClientMessageId(
            channelId: $data->channelId,
            clientMessageId: $data->clientMessageId,
            panel: $data->panel,
        );
    }
}
