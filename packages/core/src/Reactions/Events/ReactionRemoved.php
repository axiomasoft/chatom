<?php

declare(strict_types=1);

namespace Chatom\Reactions\Events;

use Chatom\Messages\Models\Message;

/**
 * The fact that an actor removed their emoji reaction from a message. The
 * reaction row is gone, so this carries the message (with refreshed
 * reaction_summary), the actor id and the emoji that was removed.
 */
readonly class ReactionRemoved
{
    public function __construct(
        public Message $message,
        public string|int $userId,
        public string $emoji,
    ) {}
}
