<?php

declare(strict_types=1);

namespace Chatom\Authorization\Policies;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Attributes\Spi;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Data\MemberView;
use Chatom\Spaces\Data\SpaceId;

/**
 * Channel-level authorization for the HTTP access layer. The decision reuses the
 * existing read-only evaluator (SenderAuthorization): membership comes from the
 * channel roster, and management actions (update/delete/addMember) consult the
 * ChannelTypeDefinition grant matrix (F4) — the rules are not re-implemented here.
 *
 * The acting subject is a Actor (chatom is headless), so the methods take the
 * actor explicitly rather than relying on an Authenticatable Gate user.
 *
 * Not final: a space may swap in its own policy via Space::policies(['channel' =>
 * CustomChannelPolicy::class]) and reuse the grant logic through parent::. The
 * subclass must itself be `readonly` (PHP only lets a readonly class be extended
 * by another readonly class).
 */
#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
readonly class ChannelPolicy
{
    public function __construct(
        private Authorizer $authorization,
        private ActorDirectory $actors,
    ) {}

    /**
     * A member may view the channel.
     */
    public function view(Actor $actor, Channel $channel): bool
    {
        return $this->isMember($actor, $channel);
    }

    /**
     * Updating the channel requires the UpdateChannel grant for the actor's role.
     */
    public function update(Actor $actor, Channel $channel): bool
    {
        return $this->allows($actor, $channel, ChannelAction::UpdateChannel);
    }

    /**
     * Deleting (and archiving) the channel requires the UpdateChannel grant: it is
     * a channel-management action reserved for privileged roles.
     */
    public function delete(Actor $actor, Channel $channel): bool
    {
        return $this->allows($actor, $channel, ChannelAction::UpdateChannel);
    }

    /**
     * Adding (or removing) members requires the AddMembers grant.
     */
    public function addMember(Actor $caller, Channel $channel, Actor $target): bool
    {
        if ((string) $caller->getChatomId() === (string) $target->getChatomId()) {
            return $this->isMember($caller, $channel);
        }

        return $this->allows($caller, $channel, ChannelAction::AddMembers);
    }

    /**
     * Removing members requires the RemoveMembers grant, except a member may leave
     * their own seat.
     */
    public function removeMember(Actor $caller, Channel $channel, Actor $target): bool
    {
        if ((string) $caller->getChatomId() === (string) $target->getChatomId()) {
            return true;
        }

        return $this->allows($caller, $channel, ChannelAction::RemoveMembers);
    }

    /**
     * Changing a member's role requires AddMembers when the caller is not the target;
     * self role changes require an active seat.
     */
    public function changeMemberRole(Actor $caller, Channel $channel, Actor $target): bool
    {
        if ((string) $caller->getChatomId() === (string) $target->getChatomId()) {
            return $this->isMember($caller, $channel);
        }

        return $this->allows($caller, $channel, ChannelAction::AddMembers);
    }

    /**
     * Muting requires the MuteMembers grant, except a member may mute themselves.
     */
    public function muteMember(Actor $caller, Channel $channel, Actor $target): bool
    {
        if ((string) $caller->getChatomId() === (string) $target->getChatomId()) {
            return $this->isMember($caller, $channel);
        }

        return $this->allows($caller, $channel, ChannelAction::MuteMembers);
    }

    /**
     * Whether the actor's role is granted the action in the channel (membership +
     * grant + not-muted), via the shared evaluator.
     */
    private function allows(Actor $actor, Channel $channel, ChannelAction $action): bool
    {
        return $this->authorization->can(
            $this->actors->refOf($actor),
            $action,
            ChannelId::from((string) $channel->getKey()),
            $this->spaceId($channel),
        );
    }

    private function isMember(Actor $actor, Channel $channel): bool
    {
        return $this->authorization->memberOf(
            ChannelId::from((string) $channel->getKey()),
            $this->actors->refOf($actor),
            $this->spaceId($channel),
        ) instanceof MemberView;
    }

    private function spaceId(Channel $channel): ?SpaceId
    {
        $space = $channel->getAttribute('space');

        return is_string($space) && $space !== '' ? SpaceId::from($space) : null;
    }
}
