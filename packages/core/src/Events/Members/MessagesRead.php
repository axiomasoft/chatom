<?php

declare(strict_types=1);

namespace Chatom\Events\Members;

use Chatom\Contracts\Chatable;
use Chatom\Models\Channels\Channel;

/**
 * The fact that an actor advanced their read cursor in a channel up to a given
 * message. Read-state is a pointer (last_read_message_id), so this carries the
 * channel, the reader and the message read up to — not a row per message.
 */
final class MessagesRead
{
    public function __construct(
        public readonly Channel $channel,
        public readonly Chatable $reader,
        public readonly string $lastReadMessageId,
    ) {}
}
