<?php

declare(strict_types=1);

namespace Chatom\Realtime\Events;

use Chatom\Actors\Contracts\Chatable;

/**
 * The fact that an actor's online presence changed (came online or went offline).
 * Ephemeral: presence lives in the PresenceStore (TTL), never the database. The
 * $online flag distinguishes the two directions.
 */
final readonly class PresenceChanged
{
    public function __construct(
        public Chatable $actor,
        public bool $online,
    ) {}
}
