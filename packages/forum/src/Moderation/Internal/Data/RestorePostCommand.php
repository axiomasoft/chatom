<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Data;

use Chatom\Actors\Contracts\Actor;
use Chatom\Messages\Models\Message;

/**
 * Command describing a moderator RESTORE of a hidden forum post: the post and the
 * acting moderator. The single input shape for RestorePostAction — built by the
 * controller from the resolved + authorized message, never a Request itself.
 */
final readonly class RestorePostCommand
{
    public function __construct(
        public Message $message,
        public Actor $actor,
        public int $expectedRevision,
    ) {}
}
