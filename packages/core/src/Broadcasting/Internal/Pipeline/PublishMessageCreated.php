<?php

declare(strict_types=1);

namespace Chatom\Broadcasting\Internal\Pipeline;

use Chatom\Broadcasting\Internal\Services\PayloadBudget;
use Chatom\ChatManager;
use Chatom\Events\Contracts\EventEnvelopeFactory;
use Chatom\Messages\MessageVisibility;
use Chatom\Messages\Pipeline\SentMessage;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Realtime\Internal\Drivers\NullBroadcastDriver;
use Chatom\Spaces\Contracts\SpaceDefinitions;

final readonly class PublishMessageCreated implements Stage
{
    public function __construct(private ChatManager $manager, private SpaceDefinitions $spaces, private PayloadBudget $budget, private EventEnvelopeFactory $envelopes) {}

    public function handle(OperationContext $context): void
    {
        $message = $context->get(SentMessage::class)->message;

        // A message the stream withholds (pending) is no live event for the channel: it joins the stream when it is restored.
        if ($message->silent || ! MessageVisibility::stream()->shows($message)) {
            return;
        }

        $space = $this->spaces->get($context->space());

        // No realtime transport selected for the space: build no envelope.
        if ($this->manager->broadcastDriver($space->driverOverride('broadcast')) instanceof NullBroadcastDriver) {
            return;
        }
        /** @var int|string $key Persisted message primary key. */
        $key = $message->getKey();
        $messageId = (string) $key;
        $channelId = (string) $message->channel_id;
        $context->actor();
        $position = $message->getAttribute('position');

        $this->manager->broadcastDriver($space->driverOverride('broadcast'))->toChannel(
            $space->spaceId(),
            $channelId,
            'chatom.message.created',
            $this->budget->fit($this->envelopes->wrap(
                wireKey: 'message.created',
                id: 'message.created:'.$messageId,
                data: [
                    'id' => $messageId,
                    'channel_id' => $channelId,
                    'sender' => get_object_vars($context->actor()),
                    'type' => $message->type->value,
                    'body' => $message->body,
                    ...(is_array($message->content) ? ['content' => $message->content] : []),
                    'client_message_id' => $message->client_message_id,
                ],
                space: $space->getId(),
                actor: $context->actor(),
                subject: 'channels/'.$channelId,
                revision: $message->revision,
                position: is_numeric($position) ? (int) $position : null,
            )->toArray()),
        );
    }
}
