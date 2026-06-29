<?php

declare(strict_types=1);

namespace Chatom\Members\Events;

use Chatom\Channels\Channel;
use Chatom\Members\ChannelMember;

/**
 * The fact that an actor became (or rejoined as) an active member of a channel.
 * Carries the channel and the membership row so listeners can read the role.
 */
final class MemberAdded
{
    public function __construct(
        public readonly Channel $channel,
        public readonly ChannelMember $member,
    ) {}
}
