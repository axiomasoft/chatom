<?php

declare(strict_types=1);

namespace Chatom\Reactions\Events;

use Chatom\Messages\Message;
use Chatom\Reactions\Reaction;

/**
 * The fact that an actor added an emoji reaction to a message. Carries both the
 * reaction row and the message (with its refreshed denormalised reaction_summary)
 * so realtime listeners can update counts without re-querying.
 */
final class ReactionAdded
{
    public function __construct(
        public readonly Message $message,
        public readonly Reaction $reaction,
    ) {}
}
