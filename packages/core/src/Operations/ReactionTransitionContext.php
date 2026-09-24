<?php

declare(strict_types=1);

namespace Chatom\Operations;

use Chatom\Models\Channels\Channel;
use Chatom\Models\Members\ChannelMember;
use Chatom\Models\Messages\Message;
use Chatom\Models\Reactions\Reaction;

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
        public ?string $panel,
    ) {}
}
