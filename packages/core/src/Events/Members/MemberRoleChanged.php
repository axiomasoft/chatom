<?php

declare(strict_types=1);

namespace Chatom\Events\Members;

use Chatom\Enums\Members\MemberRole;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Members\ChannelMember;

/**
 * The fact that a member's role in a channel changed. Carries the previous role
 * alongside the updated membership so listeners can react to the transition.
 */
final class MemberRoleChanged
{
    public function __construct(
        public readonly Channel $channel,
        public readonly ChannelMember $member,
        public readonly MemberRole $previousRole,
    ) {}
}
