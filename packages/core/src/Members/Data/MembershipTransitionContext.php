<?php

declare(strict_types=1);

namespace Chatom\Members\Data;

use Chatom\Channels\Models\Channel;
use Chatom\Members\Models\ChannelMember;

/**
 * Channel and target membership rows locked for update inside one panel transaction.
 */
final readonly class MembershipTransitionContext
{
    public function __construct(
        public Channel $channel,
        public string|int $userId,
        public ?ChannelMember $member,
        public ?string $panel,
    ) {}
}
