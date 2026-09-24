<?php

declare(strict_types=1);

namespace Chatom\Operations;

use Chatom\Models\Channels\Channel;
use Chatom\Models\Messages\Message;

/**
 * Rows locked for one message command (channel, then message when present).
 */
final readonly class MessageTransitionContext
{
    public function __construct(
        public Channel $channel,
        public ?Message $message,
        public ?string $panel,
    ) {}
}
