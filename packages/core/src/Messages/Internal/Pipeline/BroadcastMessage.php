<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\ChatManager;
use Chatom\Events\EventEnvelope;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Models\Message;
use Chatom\Messages\Pipeline\SentMessage;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Spaces\Internal\SpaceRegistry;

final readonly class BroadcastMessage implements Stage
{
    public function __construct(
        private ChatManager $manager,
        private SpaceRegistry $spaces,
    ) {}

    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof SendMessageInput);

        if (! $data->silent) {
            $message = $context->get(SentMessage::class)->message;
            $space = $this->spaces->get($data->space ?? 'default');
            $broadcastDriver = $space->driverOverride('broadcast');

            $this->broadcast(data: $data, message: $message, driver: $broadcastDriver, spaceId: $space->getId());
        }

    }

    private function broadcast(SendMessageInput $data, Message $message, ?string $driver, string $spaceId): void
    {
        $messageId = (string) $message->getKey();
        $senderId = (string) $data->sender->getChatomId();
        $revision = (int) $message->getAttribute('revision');
        $position = $message->getAttribute('position');

        $this->manager->broadcastDriver($driver)->toChannel(
            channelId: $data->channelId,
            event: 'message.created',
            payload: EventEnvelope::wrap(
                wireKey: 'message.created',
                eventId: 'message.created:'.$messageId,
                data: [
                    'id' => $messageId,
                    'channel_id' => $data->channelId,
                    'sender_id' => $senderId,
                    'type' => $message->type->value,
                    'body' => $message->body,
                    'client_message_id' => $message->client_message_id,
                ],
                space: $spaceId,
                actorId: $senderId,
                resourceRevision: $revision,
                channelPosition: is_numeric($position) ? (int) $position : null,
            ),
        );
    }
}
