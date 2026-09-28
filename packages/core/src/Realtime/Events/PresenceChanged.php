<?php

declare(strict_types=1);

namespace Chatom\Realtime\Events;

use Chatom\Actors\Contracts\Actor;

/**
 * The fact that an actor's online presence changed (came online or went offline).
 * Ephemeral: presence lives in the PresenceStore (TTL), never the database. The
 * $online flag distinguishes the two directions.
 */
final readonly class PresenceChanged
{
    public function __construct(
        public Actor $actor,
        public bool $online,
    ) {}
}
