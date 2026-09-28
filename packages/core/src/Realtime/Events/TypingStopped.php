<?php

declare(strict_types=1);

namespace Chatom\Realtime\Events;

use Chatom\Actors\Contracts\Chatable;
use Chatom\Channels\Models\Channel;

/**
 * The fact that an actor stopped typing in a channel (explicitly or by letting
 * the typing key expire). Ephemeral, broadcast-only, never stored.
 */
final readonly class TypingStopped
{
    public function __construct(
        public Channel $channel,
        public Chatable $actor,
    ) {}
}
