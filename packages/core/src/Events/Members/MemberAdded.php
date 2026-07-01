<?php

declare(strict_types=1);

namespace Chatom\Events\Members;

use Chatom\Models\Channels\Channel;
use Chatom\Models\Members\ChannelMember;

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
