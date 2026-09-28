<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Services;

use Chatom\Actors\Contracts\Chatable;
use Chatom\Authorization\SenderAuthorization;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Models\ChannelMember;

/**
 * Read-only evaluator for the two forum moderation gates, both flowing through the SAME
 * member+grant path (core's SenderAuthorization) the votes / accept-answer slices use —
 * no ad-hoc role check, no new grant to keep in sync.
 *
 *   - FLAG: reporting a post requires channel MEMBERSHIP only. Any active member of the
 *     topic channel may flag a post (a non-member has no ChannelMember and is denied →
 *     the controller turns that into a 403). No special grant: flagging is a baseline
 *     member capability, distinct from the moderator power to act on a flag.
 *
 *   - MODERATE (hide / restore / resolve a flag): requires membership PLUS the
 *     ChannelAction::DeleteAnyMessage grant on the forum_topic type — the existing
 *     "act on anyone's post" moderator capability in the grant matrix (owner/moderator
 *     roles hold it, a plain member does not). Reusing it means a deployment that grants
 *     DeleteAnyMessage to a role makes that role a forum moderator too, with no forum-
 *     specific grant to configure.
 *
 * No persistence, no Request — a pure evaluator (canon: *Service read-only).
 */
final readonly class ForumModerationAuthorization
{
    public function __construct(
        private SenderAuthorization $sender,
    ) {}

    /**
     * Whether $actor may flag a post in $channel: they must be an active member. A
     * non-member is denied (403). Flagging your own post is permitted — the gate is
     * membership, not authorship.
     */
    public function canFlag(Channel $channel, Chatable $actor): bool
    {
        return $this->memberOf($channel, $actor) !== null;
    }

    /**
     * Whether $actor may perform a moderator action (hide / restore / resolve a flag) in
     * $channel: they must be an active member AND their seat role must be granted
     * ChannelAction::DeleteAnyMessage on the forum_topic type. A non-member or a member
     * lacking the grant is denied (403).
     */
    public function canModerate(Channel $channel, Chatable $actor): bool
    {
        $member = $this->memberOf($channel, $actor);

        if ($member === null) {
            return false;
        }

        return $this->sender->allows(
            member: $member,
            action: ChannelAction::DeleteAnyMessage,
            channelType: (string) $channel->getAttribute('type'),
        );
    }

    /**
     * The acting actor's ChannelMember seat on $channel, resolved on the RIGHT per-space
     * roster, or null when they are not a member.
     */
    private function memberOf(Channel $channel, Chatable $actor): ?ChannelMember
    {
        return $this->sender->memberOf(
            channelId: (string) $channel->getKey(),
            userId: $actor->getChatomId(),
            space: $this->spaceOf($channel),
        );
    }

    /**
     * The space the channel lives on, read from its discriminator column, so the
     * membership lookup hits the RIGHT per-space roster (forum_members on the forum
     * space) rather than the default chatom_channel_members. Null = the default space.
     */
    private function spaceOf(Channel $channel): ?string
    {
        $space = $channel->getAttribute('space');

        return is_string($space) ? $space : null;
    }
}
