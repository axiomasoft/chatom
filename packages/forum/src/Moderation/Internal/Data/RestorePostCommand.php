<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Data;

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Models\Channel;
use Chatom\Messages\Models\Message;

/**
 * Command describing a moderator RESTORE of a hidden forum post: the post, its channel and the
 * acting moderator. The single input of the forum.restore-post operation — built by the
 * controller from the resolved message + channel and validated request, never a Request itself.
 */
final readonly class RestorePostCommand
{
    public function __construct(
        public Message $message,
        public Channel $channel,
        public Actor $actor,
        public int $expectedRevision,
    ) {}
}
