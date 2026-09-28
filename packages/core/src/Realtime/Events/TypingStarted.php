<?php

declare(strict_types=1);

namespace Chatom\Realtime\Events;

use Chatom\Actors\Contracts\Chatable;
use Chatom\Channels\Models\Channel;

/**
 * The fact that an actor started typing in a channel. Ephemeral: derived from the
 * PresenceStore typing key, broadcast over the realtime transport, never stored.
 */
final readonly class TypingStarted
{
    public function __construct(
        public Channel $channel,
        public Chatable $actor,
    ) {}
}
