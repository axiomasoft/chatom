<?php

declare(strict_types=1);

namespace Chatom\Operations;

use Chatom\Models\Channels\Channel;
use Chatom\Models\Members\ChannelMember;
use Chatom\Models\Messages\Message;
use Chatom\Models\Pins\Pin;

/**
 * Rows locked for one pin command (channel, membership, message, pin key).
 */
final readonly class PinTransitionContext
{
    public function __construct(
        public Channel $channel,
        public ?ChannelMember $member,
        public ?Message $message,
        public ?Pin $pin,
        public string|int $pinnedBy,
        public ?string $panel,
    ) {}
}
