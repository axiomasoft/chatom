<?php

declare(strict_types=1);

namespace Chatom\Events\Presence;

use Chatom\Contracts\Chatable;
use Chatom\Models\Channels\Channel;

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
