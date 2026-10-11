<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Channels\Models\Channel;
use Chatom\Forum\Internal\Services\ForumActorGuard;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Members\Data\MemberView;
use Chatom\Spaces\Data\SpaceId;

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
        private Authorizer $authorization,
        private ActorDirectory $actors,
        private ForumActorGuard $guard,
    ) {}

    /**
     * Whether $actor may flag a post in $channel: they must be an active member. A
     * non-member is denied (403). Flagging your own post is permitted — the gate is
     * membership, not authorship. $locked (Reauthorize) locks the rows first.
     */
    public function canFlag(Channel $channel, Actor $actor, bool $locked = false): bool
    {
        if ($locked) {
            if (! $this->guard->lockedAllows(channel: $channel, actor: $actor, action: null, write: false)) {
                return false;
            }
        } else {
            $this->guard->assertOpen($channel, write: false);
        }

        return $this->authorization->memberOf(
            ChannelId::from(StoredValue::string($channel->getKey())),
            $this->actors->refOf($actor),
            $this->spaceId($channel),
        ) instanceof MemberView;
    }

    /**
     * Whether $actor may perform a moderator action (hide / restore / resolve a flag) in
     * $channel: they must be an active member AND their seat role must be granted
     * ChannelAction::DeleteAnyMessage on the forum_topic type. A non-member or a member
     * lacking the grant is denied (403). $locked (Reauthorize) locks the rows first.
     */
    public function canModerate(Channel $channel, Actor $actor, bool $locked = false): bool
    {
        if ($locked) {
            if (! $this->guard->lockedAllows(channel: $channel, actor: $actor, action: ChannelAction::DeleteAnyMessage, write: false)) {
                return false;
            }
        } else {
            $this->guard->assertOpen($channel, write: false);
        }

        return $this->authorization->can(
            $this->actors->refOf($actor),
            ChannelAction::DeleteAnyMessage,
            ChannelId::from(StoredValue::string($channel->getKey())),
            $this->spaceId($channel),
        );
    }

    private function spaceId(Channel $channel): SpaceId
    {
        $space = $this->spaceOf($channel);

        return SpaceId::from($space);
    }

    /**
     * The space the channel lives on, read from its model storage owner, so the
     * membership lookup hits the RIGHT per-space roster (forum_members on the forum
     * space) rather than the default chatom_channel_members. Null = the default space.
     */
    private function spaceOf(Channel $channel): string
    {
        return $channel->chatomSpaceId();
    }
}
