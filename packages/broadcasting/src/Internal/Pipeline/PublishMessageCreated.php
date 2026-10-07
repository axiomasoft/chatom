<?php

declare(strict_types=1);

namespace Chatom\Broadcasting\Internal\Pipeline;

use Chatom\ChatManager;
use Chatom\Events\EventEnvelope;
use Chatom\Messages\Pipeline\SentMessage;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Spaces\Contracts\SpaceDefinitions;

final readonly class PublishMessageCreated implements Stage
{
    public function __construct(private ChatManager $manager, private SpaceDefinitions $spaces) {}

    public function handle(OperationContext $context): void
    {
        $message = $context->get(SentMessage::class)->message;

        if ($message->silent) {
            return;
        }

        $space = $this->spaces->get($context->space());
        /** @var int|string $key Persisted message primary key. */
        $key = $message->getKey();
        $messageId = (string) $key;
        $channelId = (string) $message->channel_id;
        $senderId = $context->actor()->id;
        $position = $message->getAttribute('position');

        $this->manager->broadcastDriver($space->driverOverride('broadcast'))->toChannel(
            channelId: $channelId,
            event: 'chatom.message.created',
            payload: EventEnvelope::wrap(
                wireKey: 'message.created',
                id: 'message.created:'.$messageId,
                data: [
                    'id' => $messageId,
                    'channel_id' => $channelId,
                    'sender' => get_object_vars($context->actor()),
                    'type' => $message->type->value,
                    'body' => $message->body,
                    'client_message_id' => $message->client_message_id,
                ],
                space: $space->getId(),
                actor: $context->actor(),
                subject: 'channels/'.$channelId,
                revision: $message->revision,
                position: is_numeric($position) ? (int) $position : null,
            ),
        );
    }
}
