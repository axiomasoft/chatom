<?php

declare(strict_types=1);

namespace Chatom\Events\Pins;

use Chatom\Models\Channels\Channel;
use Chatom\Models\Messages\Message;

/**
 * The fact that an actor unpinned a message in a channel. The pin row is gone, so
 * this carries the channel, the message and the actor id. Dispatched after the
 * unpin commits.
 */
final class MessageUnpinned
{
    public function __construct(
        public readonly Channel $channel,
        public readonly Message $message,
        public readonly string|int $userId,
    ) {}
}
