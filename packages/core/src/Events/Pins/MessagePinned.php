<?php

declare(strict_types=1);

namespace Chatom\Events\Pins;

use Chatom\Models\Channels\Channel;
use Chatom\Models\Messages\Message;
use Chatom\Models\Pins\Pin;

/**
 * The fact that an actor pinned a message in a channel. Carries the pin row, the
 * channel and the message so realtime listeners can surface the new pin without
 * re-querying. Dispatched after the pin commits.
 */
final class MessagePinned
{
    public function __construct(
        public readonly Channel $channel,
        public readonly Message $message,
        public readonly Pin $pin,
    ) {}
}
