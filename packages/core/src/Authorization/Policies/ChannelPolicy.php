<?php

declare(strict_types=1);

namespace Chatom\Authorization\Policies;

use Chatom\Actors\Contracts\Chatable;
use Chatom\Authorization\SenderAuthorization;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Models\ChannelMember;

/**
 * Channel-level authorization for the HTTP access layer. The decision reuses the
 * existing read-only evaluator (SenderAuthorization): membership comes from the
 * channel roster, and management actions (update/delete/addMember) consult the
 * ChannelTypeDefinition grant matrix (F4) — the rules are not re-implemented here.
 *
 * The acting subject is a Chatable (chatom is headless), so the methods take the
 * actor explicitly rather than relying on an Authenticatable Gate user.
 *
 * Not final: a panel may swap in its own policy via Panel::policies(['channel' =>
 * CustomChannelPolicy::class]) and reuse the grant logic through parent::. The
 * subclass must itself be `readonly` (PHP only lets a readonly class be extended
 * by another readonly class).
 */
readonly class ChannelPolicy
{
    public function __construct(
        private SenderAuthorization $authorization,
    ) {}

    /**
     * A member may view the channel.
     */
    public function view(Chatable $actor, Channel $channel): bool
    {
        return $this->memberOf($actor, $channel) instanceof ChannelMember;
    }

    /**
     * Updating the channel requires the UpdateChannel grant for the actor's role.
     */
    public function update(Chatable $actor, Channel $channel): bool
    {
        return $this->allows($actor, $channel, ChannelAction::UpdateChannel);
    }

    /**
     * Deleting (and archiving) the channel requires the UpdateChannel grant: it is
     * a channel-management action reserved for privileged roles.
     */
    public function delete(Chatable $actor, Channel $channel): bool
    {
        return $this->allows($actor, $channel, ChannelAction::UpdateChannel);
    }

    /**
     * Adding (or removing) members requires the AddMembers grant.
     */
    public function addMember(Chatable $caller, Channel $channel, Chatable $target): bool
    {
        if ((string) $caller->getChatomId() === (string) $target->getChatomId()) {
            return $this->memberOf($caller, $channel) instanceof ChannelMember;
        }

        return $this->allows($caller, $channel, ChannelAction::AddMembers);
    }

    /**
     * Removing members requires the RemoveMembers grant, except a member may leave
     * their own seat.
     */
    public function removeMember(Chatable $caller, Channel $channel, Chatable $target): bool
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
    public function changeMemberRole(Chatable $caller, Channel $channel, Chatable $target): bool
    {
        if ((string) $caller->getChatomId() === (string) $target->getChatomId()) {
            return $this->memberOf($caller, $channel) instanceof ChannelMember;
        }

        return $this->allows($caller, $channel, ChannelAction::AddMembers);
    }

    /**
     * Muting requires the MuteMembers grant, except a member may mute themselves.
     */
    public function muteMember(Chatable $caller, Channel $channel, Chatable $target): bool
    {
        if ((string) $caller->getChatomId() === (string) $target->getChatomId()) {
            return $this->memberOf($caller, $channel) instanceof ChannelMember;
        }

        return $this->allows($caller, $channel, ChannelAction::MuteMembers);
    }

    /**
     * Whether the actor's role is granted the action in the channel (membership +
     * grant + not-muted), via the shared evaluator.
     */
    private function allows(Chatable $actor, Channel $channel, ChannelAction $action): bool
    {
        $member = $this->memberOf($actor, $channel);

        if (! $member instanceof ChannelMember) {
            return false;
        }

        return $this->authorization->allows(
            member: $member,
            action: $action,
            channelType: (string) $channel->getAttribute('type'),
        );
    }

    private function memberOf(Chatable $actor, Channel $channel): ?ChannelMember
    {
        return $this->authorization->memberOf(
            channelId: (string) $channel->getKey(),
            userId: $actor->getChatomId(),
            panel: $this->panelOf($channel),
        );
    }

    private function panelOf(Channel $channel): ?string
    {
        $panel = $channel->getAttribute('panel');

        return is_string($panel) ? $panel : null;
    }
}
