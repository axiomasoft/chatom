<?php

declare(strict_types=1);

namespace Chatom\Broadcasting\Internal\Services;

use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\FindChannel;
use Chatom\ChatManager;
use Chatom\Documents\Pipeline\NodeMutation;
use Chatom\Events\EventEnvelope;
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
    ) {}

    public function messageEdited(OperationContext $context): void
    {
        $message = $context->get(MessageMutation::class)->message;
        $messageId = $message->id->value;
        $revision = $message->revision;

        $this->fanOut($context, $message->channel->value, 'message.updated', 'message.updated:'.$messageId.':'.$revision, null, [
            'id' => $messageId,
            'channel_id' => $message->channel->value,
            'type' => $message->type->value,
            'body' => $message->body,
            'edited_at' => $message->editedAt?->format(DATE_ATOM),
        ], $revision, $message->position);
    }

    public function messageDeleted(OperationContext $context): void
    {
        $mutation = $context->get(MessageMutation::class);
        $message = $mutation->message;
        $messageId = $message->id->value;
        $revision = $message->revision;

        $this->fanOut($context, $message->channel->value, 'message.deleted', 'message.deleted:'.$messageId.':'.$revision, null, [
            'id' => $messageId,
            'channel_id' => $message->channel->value,
            'scope' => $mutation->deleteScope?->value,
        ], $revision, $message->position);
    }

    public function reactionAdded(OperationContext $context): void
    {
        $mutation = $context->get(ReactionMutation::class);
        $this->fanOut($context, $mutation->channelId, 'reaction.added', 'reaction.added:'.$mutation->reactionId, $mutation->actorId, [
            'message_id' => $mutation->messageId,
            'channel_id' => $mutation->channelId,
            'emoji' => $mutation->emoji,
            'user_id' => $mutation->actorId,
            'actor_id' => $mutation->actorId,
        ]);
    }

    public function reactionRemoved(OperationContext $context): void
    {
        $mutation = $context->get(ReactionMutation::class);
        $this->fanOut($context, $mutation->channelId, 'reaction.removed', 'reaction.removed:'.$mutation->messageId.':'.$mutation->actorId.':'.$mutation->emoji, $mutation->actorId, [
            'message_id' => $mutation->messageId,
            'channel_id' => $mutation->channelId,
            'emoji' => $mutation->emoji,
            'user_id' => $mutation->actorId,
            'actor_id' => $mutation->actorId,
        ]);
    }

    public function nodeUpdated(OperationContext $context): void
    {
        $mutation = $context->get(NodeMutation::class);
        $this->fanOut($context, $mutation->channelId, 'extension.updated', 'extension.updated:'.$mutation->instanceId.':'.$mutation->version, $mutation->actorId, [
            'message_id' => $mutation->messageId,
            'channel_id' => $mutation->channelId,
            'instance_id' => $mutation->instanceId,
            'type' => $mutation->type,
            'version' => $mutation->version,
            'data' => $mutation->data,
            'actor_id' => $mutation->actorId,
            'idempotency_key' => $mutation->idempotencyKey,
        ], $mutation->version);

        if ($mutation->viewerState === null) {
            return;
        }

        $this->fanOutToViewer($context, $mutation->actorId, 'viewer.extension_state', 'viewer.extension_state:'.$mutation->instanceId.':'.$mutation->actorId.':'.$mutation->version, $mutation->actorId, [
            'message_id' => $mutation->messageId,
            'channel_id' => $mutation->channelId,
            'instance_id' => $mutation->instanceId,
            'type' => $mutation->type,
            'version' => $mutation->version,
            'viewer_state' => $mutation->viewerState,
            'actor_id' => $mutation->actorId,
            'idempotency_key' => $mutation->idempotencyKey,
        ], $mutation->version);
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
        $this->fanOut($context, $mutation->channelId, 'member.added', 'member.added:'.$mutation->channelId.':'.$mutation->memberId, null, [
            'channel_id' => $mutation->channelId,
            'user_id' => $mutation->memberId,
            'role' => $mutation->role?->value,
        ]);
    }

    public function memberRemoved(OperationContext $context): void
    {
        $mutation = $context->get(MembershipMutation::class);
        $this->fanOut($context, $mutation->channelId, 'member.removed', 'member.removed:'.$mutation->channelId.':'.$mutation->memberId, null, [
            'channel_id' => $mutation->channelId,
            'user_id' => $mutation->memberId,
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

        $eventId = $mutation->channelId.':'.$mutation->readerId.':'.$mutation->lastReadMessageId;
        $data = [
            'channel_id' => $mutation->channelId,
            'reader_id' => $mutation->readerId,
            'last_read_message_id' => $mutation->lastReadMessageId,
        ];
        $this->fanOut($context, $mutation->channelId, 'message.read', 'message.read:'.$eventId, $mutation->readerId, $data);
        $this->fanOutToViewer($context, $mutation->readerId, 'viewer.read', 'viewer.read:'.$eventId, $mutation->readerId, [
            ...$data,
            'unread_count' => $this->readState->unreadCount(new UnreadCount(
                channel: ChannelId::from($mutation->channelId),
                actor: $context->actor(),
                space: $context->space(),
            )),
        ]);
    }

    /** @param array<string, mixed> $data */
    private function fanOut(OperationContext $context, string $channelId, string $event, string $eventId, ?string $actorId, array $data, ?int $revision = null, ?int $position = null): void
    {
        $space = $this->spaces->get($context->space());
        $this->manager->broadcastDriver($space->driverOverride('broadcast'))->toChannel(
            channelId: $channelId,
            event: $event,
            payload: EventEnvelope::wrap(wireKey: $event, eventId: $eventId, data: $data, space: $space->getId(), actorId: $actorId, resourceRevision: $revision, channelPosition: $position),
        );
    }

    /** @param array<string, mixed> $data */
    private function fanOutToViewer(OperationContext $context, string $userId, string $event, string $eventId, ?string $actorId, array $data, ?int $revision = null): void
    {
        $space = $this->spaces->get($context->space());
        $this->manager->broadcastDriver($space->driverOverride('broadcast'))->toUser(
            userId: $userId,
            event: $event,
            payload: EventEnvelope::wrap(wireKey: $event, eventId: $eventId, data: $data, space: $space->getId(), actorId: $actorId, resourceRevision: $revision, shared: false),
        );
    }
}
