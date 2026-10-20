<?php

declare(strict_types=1);

namespace Chatom\Forum\Votes\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Channels\Models\Channel;
use Chatom\Forum\Internal\Services\ForumActorGuard;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Spaces\Data\SpaceId;

/**
 * Read-only evaluator for the forum vote gate. Voting on a post requires channel
 * MEMBERSHIP plus the appropriate grant on the topic's channel type — reusing core's
 * SenderAuthorization so the membership + grant + mute rules are not duplicated. A
 * non-member has no ChannelMember and is therefore denied (the controller turns that
 * into a 403 ActionNotAllowedException).
 *
 * The grant axis reused is ChannelAction::InteractWithExtension: a vote is an
 * interaction on a post, the same capability a poll vote / button press needs, so a
 * deployment that disables interaction for a role disables voting too — no new
 * vote-specific grant to keep in sync.
 *
 * Self-vote is ALLOWED by default: the OP may up- or down-vote their own post. This
 * is a deliberate v1 choice (Reddit/Discourse self-vote semantics differ; the lean
 * v1 keeps the rule simple — one gate, no author special-case). A later slice may add
 * a config toggle. No persistence, no Request — a pure evaluator (canon: *Service
 * read-only).
 */
final readonly class ForumVoteAuthorization
{
    public function __construct(
        private Authorizer $authorization,
        private ActorDirectory $actors,
        private ForumActorGuard $guard,
    ) {}

    /**
     * Whether $actor may vote on a post in $channel: they must be an active member
     * and their seat role must be granted InteractWithExtension (and not be muted).
     * Self-vote is permitted — the author is not special-cased. $locked (Reauthorize) locks the rows first.
     */
    public function canVote(Channel $channel, Actor $actor, bool $locked = false): bool
    {
        if ($locked) {
            if (! $this->guard->lockedAllows(channel: $channel, actor: $actor, action: ChannelAction::InteractWithExtension, write: true)) {
                return false;
            }
        } else {
            $this->guard->assertOpen($channel, write: true);
        }

        return $this->authorization->can(
            $this->actors->refOf($actor),
            ChannelAction::InteractWithExtension,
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
