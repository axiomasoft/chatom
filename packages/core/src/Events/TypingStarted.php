<?php

declare(strict_types=1);

namespace Chatom\Events;

use Chatom\Contracts\Chatable;
use Chatom\Models\Channel;

/**
 * The fact that an actor started typing in a channel. Ephemeral: derived from the
 * PresenceStore typing key, broadcast over the realtime transport, never stored.
 */
final class TypingStarted
{
    public function __construct(
        public readonly Channel $channel,
        public readonly Chatable $actor,
    ) {}
}
