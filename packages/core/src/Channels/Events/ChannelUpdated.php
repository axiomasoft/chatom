<?php

declare(strict_types=1);

namespace Chatom\Channels\Events;

use Chatom\Channels\Models\Channel;

/**
 * The fact that a channel's mutable attributes (name, settings, …) changed.
 */
final readonly class ChannelUpdated
{
    public function __construct(
        public Channel $channel,
    ) {}
}
