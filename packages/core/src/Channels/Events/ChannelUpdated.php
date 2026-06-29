<?php

declare(strict_types=1);

namespace Chatom\Channels\Events;

use Chatom\Channels\Channel;

/**
 * The fact that a channel's mutable attributes (name, settings, …) changed.
 */
final class ChannelUpdated
{
    public function __construct(
        public readonly Channel $channel,
    ) {}
}
