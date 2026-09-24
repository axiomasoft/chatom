<?php

declare(strict_types=1);

namespace Chatom\Events\Channels;

use Chatom\Models\Channels\Channel;

/**
 * The fact that a channel's mutable attributes (name, settings, …) changed.
 */
final readonly class ChannelUpdated
{
    public function __construct(
        public Channel $channel,
    ) {}
}
