<?php

declare(strict_types=1);

namespace Chatom\ReadState\Events;

use Chatom\Actors\Contracts\Chatable;
use Chatom\Channels\Models\Channel;

/**
 * The fact that an actor advanced their read cursor in a channel up to a given
 * message. Read-state is a pointer (last_read_message_id), so this carries the
 * channel, the reader and the message read up to — not a row per message.
 */
final readonly class MessagesRead
{
    public function __construct(
        public Channel $channel,
        public Chatable $reader,
        public string $lastReadMessageId,
    ) {}
}
