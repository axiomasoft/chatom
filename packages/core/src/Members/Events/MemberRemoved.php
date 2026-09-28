<?php

declare(strict_types=1);

namespace Chatom\Members\Events;

use Chatom\Channels\Models\Channel;

/**
 * The fact that an actor left (or was removed from) a channel. Read-state and the
 * membership row are kept (soft via left_at), so this carries the channel and the
 * actor identifier rather than the now-inactive ChannelMember.
 */
final readonly class MemberRemoved
{
    public function __construct(
        public Channel $channel,
        public string|int $userId,
    ) {}
}
