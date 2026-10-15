<?php

declare(strict_types=1);

namespace Chatom\Forum\ReadState\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Models\Channel;
use Chatom\Forum\Internal\Services\ForumActorGuard;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Members\Data\MemberView;
use Chatom\Spaces\Data\SpaceId;

/**
 * Read-only evaluator for the forum read-tracking gate. Advancing a viewer's read
 * watermark on a topic requires channel MEMBERSHIP — reusing core's SenderAuthorization
 * (the exact member path the votes/accept gates use) so the membership rule is not
 * duplicated. A non-member has no ChannelMember and is therefore denied (the controller
 * turns that into a 403 ActionNotAllowedException); a no-actor request never reaches
 * here (the chatom.user middleware 401s first).
 *
 * Only membership is required — no extra grant: reading is the baseline capability of a
 * member, and a read-state writes only the reader's own per-viewer watermark (never
 * anyone else's state). No persistence, no Request — a pure evaluator (canon: *Service
 * read-only).
 */
final readonly class ForumReadStateAuthorization
{
    public function __construct(
        private Authorizer $authorization,
        private ActorDirectory $actors,
        private ForumActorGuard $guard,
    ) {}

    /**
     * Whether $actor may advance their read watermark on $channel: they must be an
     * active member of the topic channel. $locked (Reauthorize) locks the rows first.
     */
    public function canRead(Channel $channel, Actor $actor, bool $locked = false): bool
    {
        if ($locked) {
            if (! $this->guard->lockedAllows(channel: $channel, actor: $actor, action: null, write: false)) {
                return false;
            }
        } else {
            $this->guard->assertOpen($channel, write: false);
        }

        $space = $this->spaceOf($channel);

        return $this->authorization->memberOf(
            ChannelId::from(StoredValue::string($channel->getKey())),
            $this->actors->refOf($actor),
            SpaceId::from($space),
        ) instanceof MemberView;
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
