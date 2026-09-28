<?php

declare(strict_types=1);

namespace Chatom\Forum\ReadState\Internal\Services;

use Chatom\Actors\Contracts\Chatable;
use Chatom\Authorization\SenderAuthorization;
use Chatom\Channels\Models\Channel;

/**
 * Read-only evaluator for the forum read-tracking gate. Advancing a viewer's read
 * watermark on a topic requires channel MEMBERSHIP — reusing core's SenderAuthorization
 * (the exact member path the votes/accept gates use) so the membership rule is not
 * duplicated. A non-member has no ChannelMember and is therefore denied (the controller
 * turns that into a 403 ActionNotAllowedException); a no-actor request never reaches
 * here (the chatom.user middleware 401s first).
 *
 * Only membership is required — no extra grant: reading is the baseline capability of a
 * member, and a read receipt writes only the reader's own per-viewer watermark (never
 * anyone else's state). No persistence, no Request — a pure evaluator (canon: *Service
 * read-only).
 */
final readonly class ForumReadStateAuthorization
{
    public function __construct(
        private SenderAuthorization $sender,
    ) {}

    /**
     * Whether $actor may advance their read watermark on $channel: they must be an
     * active member of the topic channel.
     */
    public function canRead(Channel $channel, Chatable $actor): bool
    {
        $member = $this->sender->memberOf(
            channelId: (string) $channel->getKey(),
            userId: $actor->getChatomId(),
            panel: $this->panelOf($channel),
        );

        return $member !== null;
    }

    /**
     * The panel the channel lives on, read from its discriminator column, so the
     * membership lookup hits the RIGHT per-panel roster (forum_members on the forum
     * panel) rather than the default chatom_channel_members. Null = the default panel.
     */
    private function panelOf(Channel $channel): ?string
    {
        $panel = $channel->getAttribute('panel');

        return is_string($panel) ? $panel : null;
    }
}
