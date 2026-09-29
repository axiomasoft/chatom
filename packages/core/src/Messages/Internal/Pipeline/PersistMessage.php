<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Messages\Contracts\MessagePipe;
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Models\Message;
use Chatom\Messages\Pipeline\SendContext;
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

    public function handle(MessagePipeData $data, Closure $next): mixed
    {
        $data = SendMessageInput::fromPipe($data);
        $this->context->setMessage($this->store(data: $data));

        return $next($data);
    }

    private function store(SendMessageInput $data): Message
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
            space: $data->space,
        );
    }
}
