<?php

declare(strict_types=1);

namespace Chatom\Members\Events;

use Chatom\Channels\Models\Channel;
use Chatom\Members\Models\ChannelMember;

/**
 * The fact that an actor became (or rejoined as) an active member of a channel.
 * Carries the channel and the membership row so listeners can read the role.
 */
final readonly class MemberAdded
{
    public function __construct(
        public Channel $channel,
        public ChannelMember $member,
    ) {}
}
