<?php

declare(strict_types=1);

namespace Chatom\Pins\Events;

use Chatom\Channels\Models\Channel;
use Chatom\Messages\Models\Message;
use Chatom\Pins\Models\Pin;

/**
 * The fact that an actor pinned a message in a channel. Carries the pin row, the
 * channel and the message so realtime listeners can surface the new pin without
 * re-querying. Dispatched after the pin commits.
 */
final readonly class MessagePinned
{
    public function __construct(
        public Channel $channel,
        public Message $message,
        public Pin $pin,
    ) {}
}
