<?php

declare(strict_types=1);

namespace Chatom\Members\Events;

use Chatom\Channels\Models\Channel;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;

/**
 * The fact that a member's role in a channel changed. Carries the previous role
 * alongside the updated membership so listeners can react to the transition.
 */
final readonly class MemberRoleChanged
{
    public function __construct(
        public Channel $channel,
        public ChannelMember $member,
        public MemberRole $previousRole,
    ) {}
}
