<?php

declare(strict_types=1);

namespace Chatom\Events\Members;

use Chatom\Models\Channels\Channel;

/**
 * The fact that an actor left (or was removed from) a channel. Read-state and the
 * membership row are kept (soft via left_at), so this carries the channel and the
 * actor id rather than the now-inactive ChannelMember.
 */
final class MemberRemoved
{
    public function __construct(
        public readonly Channel $channel,
        public readonly string|int $userId,
    ) {}
}
