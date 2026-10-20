<?php

declare(strict_types=1);

namespace Chatom\Broadcasting\Internal\Services;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\FindChannel;
use Chatom\ChatManager;
use Chatom\Documents\Pipeline\NodeMutation;
use Chatom\Events\Contracts\EventEnvelopeFactory;
use Chatom\Events\EventFamilyRegistry;
use Chatom\Members\Pipeline\BootstrappedMembers;
use Chatom\Members\Pipeline\MembershipMutation;
use Chatom\Messages\Pipeline\MessageMutation;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Reactions\Pipeline\ReactionMutation;
use Chatom\ReadState\Contracts\ReadState;
use Chatom\ReadState\Data\UnreadCount;
use Chatom\ReadState\Pipeline\ReadMutation;
use Chatom\Spaces\Contracts\SpaceDefinitions;

final readonly class RealtimePublisher
{
    public function __construct(
        private ChatManager $manager,
        private SpaceDefinitions $spaces,
        private ChannelTypeRegistry $channelTypes,
        private ReadState $readState,
        private Channels $channels,
        private PayloadBudget $budget,
        private EventEnvelopeFactory $envelopes,
    ) {}

    public function messageEdited(OperationContext $context): void
    {
        $message = $context->get(MessageMutation::class)->message;
        $messageId = $message->id->value;
        $revision = $message->revision;

        $this->fanOut($context, $message->channel->value, 'message.updated', 'message.updated:'.$messageId.':'.$revision, $context->actor(), [
            'id' => $messageId,
            'channel_id' => $message->channel->value,
            'type' => $message->type->value,
            'body' => $message->body,
            'content' => $message->content->toArray(),
            'edited_at' => $message->editedAt?->format(DATE_ATOM),
        ], $revision, $message->position);
    }

    public function messageDeleted(OperationContext $context): void
    {
        $mutation = $context->get(MessageMutation::class);
        $message = $mutation->message;
        $messageId = $message->id->value;
        $revision = $message->revision;

        $this->fanOut($context, $message->channel->value, 'message.deleted', 'message.deleted:'.$messageId.':'.$revision, $context->actor(), [
            'id' => $messageId,
            'channel_id' => $message->channel->value,
            'scope' => $mutation->deleteScope?->value,
        ], $revision, $message->position);
    }

    public function reactionAdded(OperationContext $context): void
    {
        $mutation = $context->get(ReactionMutation::class);
        $this->fanOut($context, $mutation->channelId, 'reaction.added', 'reaction.added:'.$mutation->reactionId, $context->actor(), [
            'message_id' => $mutation->messageId,
            'channel_id' => $mutation->channelId,
            'emoji' => $mutation->emoji,
            'reactor' => get_object_vars($context->actor()),
        ]);
    }

    public function reactionRemoved(OperationContext $context): void
    {
        $mutation = $context->get(ReactionMutation::class);
        $this->fanOut($context, $mutation->channelId, 'reaction.removed', 'reaction.removed:'.$context->operationId(), $context->actor(), [
            'message_id' => $mutation->messageId,
            'channel_id' => $mutation->channelId,
            'emoji' => $mutation->emoji,
            'reactor' => get_object_vars($context->actor()),
        ]);
    }

    public function nodeUpdated(OperationContext $context): void
    {
        $mutation = $context->get(NodeMutation::class);
        $this->fanOut($context, $mutation->channelId, 'extension.updated', 'extension.updated:'.$context->operationId(), $context->actor(), [
            'message_id' => $mutation->messageId,
            'channel_id' => $mutation->channelId,
            'instance_id' => $mutation->instanceId,
            'type' => $mutation->type,
            'version' => $mutation->version,
            'data' => $mutation->data,
            'actor' => get_object_vars($context->actor()),
            'idempotency_key' => $mutation->idempotencyKey,
        ]);

        if ($mutation->viewerState === null) {
            return;
        }

        $this->fanOutToViewer($context, 'viewer.extension_state', 'viewer.extension_state:'.$context->operationId(), $context->actor(), [
            'message_id' => $mutation->messageId,
            'channel_id' => $mutation->channelId,
            'instance_id' => $mutation->instanceId,
            'type' => $mutation->type,
            'version' => $mutation->version,
            'viewer_state' => $mutation->viewerState,
            'actor' => get_object_vars($context->actor()),
            'idempotency_key' => $mutation->idempotencyKey,
        ]);
    }

    public function memberAdded(OperationContext $context): void
    {
        $this->publishMemberAdded($context, $context->get(MembershipMutation::class));
    }

    public function bootstrappedMembers(OperationContext $context): void
    {
        foreach ($context->get(BootstrappedMembers::class)->members as $member) {
            $this->publishMemberAdded($context, $member);
        }
    }

    private function publishMemberAdded(OperationContext $context, MembershipMutation $mutation): void
    {
        $this->fanOut($context, $mutation->channelId, 'member.added', $mutation->eventId ?? 'member.added:'.$context->operationId(), $context->actor(), [
            'channel_id' => $mutation->channelId,
            'member' => get_object_vars(ActorRef::of($mutation->memberType, $mutation->memberId)),
            'role' => $mutation->role?->value,
        ]);
    }

    public function memberRemoved(OperationContext $context): void
    {
        $mutation = $context->get(MembershipMutation::class);
        $this->fanOut($context, $mutation->channelId, 'member.removed', $mutation->eventId ?? 'member.removed:'.$context->operationId(), $context->actor(), [
            'channel_id' => $mutation->channelId,
            'member' => get_object_vars(ActorRef::of($mutation->memberType, $mutation->memberId)),
        ]);
    }

    public function messagesRead(OperationContext $context): void
    {
        $mutation = $context->get(ReadMutation::class);
        $channel = $this->channels->find(new FindChannel(channel: ChannelId::from($mutation->channelId), space: $context->space()));

        if (! $this->channelTypes->has($channel->type)
            || ! $this->channelTypes->get($channel->type)->readEvents) {
            return;
        }

        $eventId = $context->operationId();
        $data = [
            'channel_id' => $mutation->channelId,
            'reader' => get_object_vars($context->actor()),
            'last_read_message_id' => $mutation->lastReadMessageId,
        ];
        $this->fanOut($context, $mutation->channelId, 'message.read', 'message.read:'.$eventId, $context->actor(), $data);
        $this->fanOutToViewer($context, 'viewer.read', 'viewer.read:'.$eventId, $context->actor(), [
            ...$data,
            'unread_count' => $this->readState->unreadCount(new UnreadCount(
                channel: ChannelId::from($mutation->channelId),
                actor: $context->actor(),
                space: $context->space(),
            )),
        ]);
    }

    /** @param array{channel_id?: string, ...<string, mixed>} $data */
    private function fanOut(OperationContext $context, string $channelId, string $event, string $eventId, ActorRef $actor, array $data, ?int $revision = null, ?int $position = null): void
    {
        $space = $this->spaces->get($context->space());
        $this->manager->broadcastDriver($space->driverOverride('broadcast'))->toChannel(
            $space->spaceId(),
            $channelId,
            resolve(EventFamilyRegistry::class)->requireWire($event)->type(),
            $this->budget->fit($this->envelopes->wrap(wireKey: $event, id: $eventId, data: $data, space: $space->getId(), actor: $actor, subject: isset($data['channel_id']) ? 'channels/'.$data['channel_id'] : null, revision: $revision, position: $position)->toArray()),
        );
    }

    /** @param array{channel_id?: string, ...<string, mixed>} $data */
    private function fanOutToViewer(OperationContext $context, string $event, string $eventId, ActorRef $actor, array $data, ?int $revision = null): void
    {
        $space = $this->spaces->get($context->space());
        $this->manager->broadcastDriver($space->driverOverride('broadcast'))->toUser(
            $actor,
            resolve(EventFamilyRegistry::class)->requireWire($event)->type(),
            $this->envelopes->wrap(wireKey: $event, id: $eventId, data: $data, space: $space->getId(), actor: $actor, subject: isset($data['channel_id']) ? 'channels/'.$data['channel_id'] : null, revision: $revision, shared: false)->toArray(),
        );
    }
}
