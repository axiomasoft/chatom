<?php

declare(strict_types=1);

namespace Chatom\Authorization\Internal\Policies;

use Chatom\Actors\Contracts\Chatable;
use Chatom\Authorization\SenderAuthorization;
use Chatom\Channels\Contracts\ChannelRepository;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Models\Message;

/**
 * Message-level authorization for the HTTP access layer: edit own, delete own vs
 * delete any. Ownership is the sender_id match; the "any" path falls back to the
 * channel-type grant matrix (DeleteAnyMessage) via the shared evaluator, so a
 * moderator may remove a message they did not write.
 *
 * The acting subject is a Chatable (chatom is headless), so the methods take the
 * actor explicitly rather than relying on an Authenticatable Gate user.
 *
 * Not final: a panel may swap in its own policy via Panel::policies(['message' =>
 * CustomMessagePolicy::class]) and reuse the grant logic through parent::. The
 * subclass must itself be `readonly` (PHP only lets a readonly class be extended
 * by another readonly class).
 */
readonly class MessagePolicy
{
    public function __construct(
        private SenderAuthorization $authorization,
        private ChannelRepository $channels,
    ) {}

    /**
     * Editing a message requires the EditOwnMessage grant and ownership.
     */
    public function update(Chatable $actor, Message $message): bool
    {
        if (! $this->owns($actor, $message)) {
            return false;
        }

        return $this->grantHolds($actor, $message, ChannelAction::EditOwnMessage);
    }

    /**
     * Deleting a message: the owner needs DeleteOwnMessage; a non-owner needs
     * DeleteAnyMessage (moderation).
     */
    public function delete(Chatable $actor, Message $message): bool
    {
        $action = $this->owns($actor, $message)
            ? ChannelAction::DeleteOwnMessage
            : ChannelAction::DeleteAnyMessage;

        return $this->grantHolds($actor, $message, $action);
    }

    private function owns(Chatable $actor, Message $message): bool
    {
        return (string) $message->getAttribute('sender_id') === (string) $actor->getChatomId();
    }

    /**
     * Whether the actor's role in the message's channel is granted the action.
     */
    private function grantHolds(Chatable $actor, Message $message, ChannelAction $action): bool
    {
        $panel = $this->panelOf($message);
        $channelId = (string) $message->getAttribute('channel_id');

        $channel = $this->channels->find(id: $channelId, panel: $panel);

        if (! $channel instanceof Channel) {
            return false;
        }

        $member = $this->authorization->memberOf(
            channelId: $channelId,
            userId: $actor->getChatomId(),
            panel: $panel,
        );

        if (! $member instanceof ChannelMember) {
            return false;
        }

        return $this->authorization->allows(
            member: $member,
            action: $action,
            channelType: (string) $channel->getAttribute('type'),
        );
    }

    private function panelOf(Message $message): ?string
    {
        $panel = $message->getAttribute('panel');

        return is_string($panel) ? $panel : null;
    }
}
