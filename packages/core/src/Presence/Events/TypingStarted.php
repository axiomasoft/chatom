<?php

declare(strict_types=1);

namespace Chatom\Presence\Events;

use Chatom\Channels\Channel;
use Chatom\Contracts\Chatable;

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
