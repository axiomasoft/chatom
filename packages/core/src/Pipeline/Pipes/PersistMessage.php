<?php

declare(strict_types=1);

namespace Chatom\Pipeline\Pipes;

use Chatom\Contracts\Messages\MessagePipe;
use Chatom\Contracts\Messages\MessageRepository;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Enums\Messages\MessageStatus;
use Chatom\Models\Messages\Message;
use Chatom\Pipeline\SendContext;
use Closure;

/**
 * Persists a new message. Keyed retries never reach this pipe: the receipt
 * store returns the committed row before the created branch runs. A send
 * without a client key is a new message on every call.
 */
final readonly class PersistMessage implements MessagePipe
{
    public function __construct(
        private MessageRepository $messages,
        private SendContext $context,
    ) {}

    public function handle(SendMessageData $data, Closure $next): mixed
    {
        $this->context->setMessage($this->store(data: $data));

        return $next($data);
    }

    private function store(SendMessageData $data): Message
    {
        return $this->messages->create(
            attributes: [
                'channel_id' => $data->channelId,
                'sender_id' => $data->sender->getChatomId(),
                'type' => $data->type,
                'content' => $data->content?->toArray(),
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
}
