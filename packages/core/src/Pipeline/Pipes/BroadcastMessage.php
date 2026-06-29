<?php

declare(strict_types=1);

namespace Chatom\Pipeline\Pipes;

use Chatom\ChatManager;
use Chatom\Contracts\MessagePipe;
use Chatom\Data\SendMessageData;
use Chatom\Pipeline\SendContext;
use Closure;

/**
 * Pipe 8 — side-effect, AFTER the boundary. Fans the stored message out over the
 * realtime transport via the configured BroadcastDriver. With the Null driver
 * this is silent (tests/CI). Runs only once a message exists; a silent message
 * is not broadcast.
 */
final readonly class BroadcastMessage implements MessagePipe
{
    public function __construct(
        private ChatManager $manager,
        private SendContext $context,
    ) {}

    public function handle(SendMessageData $data, Closure $next): mixed
    {
        if ($this->context->hasMessage() && ! $data->silent) {
            $message = $this->context->message();

            $this->manager->broadcastDriver()->toChannel(
                channelId: $data->channelId,
                event: 'message.created',
                payload: [
                    'id' => (string) $message->getKey(),
                    'channel_id' => $data->channelId,
                    'sender_id' => (string) $data->sender->getChatomId(),
                    'type' => $message->type->value,
                    'body' => $message->body,
                ],
            );
        }

        return $next($data);
    }
}
