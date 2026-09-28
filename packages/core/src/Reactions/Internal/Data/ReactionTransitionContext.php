<?php

declare(strict_types=1);

namespace Chatom\Reactions\Internal\Data;

use Chatom\Channels\Models\Channel;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Models\Message;
use Chatom\Reactions\Models\Reaction;

/**
 * Rows locked for one reaction command (channel, membership, message, reaction key).
 */
final readonly class ReactionTransitionContext
{
    public function __construct(
        public Channel $channel,
        public ?ChannelMember $member,
        public ?Message $message,
        public ?Reaction $reaction,
        public string|int $userId,
        public string $emoji,
        public ?string $space,
    ) {}
}
