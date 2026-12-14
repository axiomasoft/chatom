<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Contracts;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Data\MessageId;
use Chatom\Spaces\Data\SpaceId;

/**
 * Host-supplied visibility policy for transcript history compilation and SSE event streaming.
 *
 * Implementations enforce host-specific moderation, role, or ownership visibility rules
 * without embedding host domain logic inside this adapter package.
 */
interface VisibilityPolicy
{
    /**
     * Decide whether a message in the given space/channel is currently visible to the viewer.
     */
    public function isMessageVisible(SpaceId $space, ChannelId $channel, ActorRef $viewer, MessageId $messageId): bool;

    /**
     * Decide whether a per-channel event (message.created, message.hidden, turn.status)
     * may be emitted to the viewer over SSE.
     */
    public function isEventVisible(SpaceId $space, ChannelId $channel, ActorRef $viewer, string $kind, string $payloadRef): bool;
}
