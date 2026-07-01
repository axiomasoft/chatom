<?php

declare(strict_types=1);

namespace Chatom\Events\Reactions;

use Chatom\Models\Messages\Message;
use Chatom\Models\Reactions\Reaction;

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
