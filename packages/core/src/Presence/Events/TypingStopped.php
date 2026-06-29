<?php

declare(strict_types=1);

namespace Chatom\Presence\Events;

use Chatom\Channels\Channel;
use Chatom\Contracts\Chatable;

/**
 * The fact that an actor stopped typing in a channel (explicitly or by letting
 * the typing key expire). Ephemeral, broadcast-only, never stored.
 */
final class TypingStopped
{
    public function __construct(
        public readonly Channel $channel,
        public readonly Chatable $actor,
    ) {}
}
