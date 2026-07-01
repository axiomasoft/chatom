<?php

declare(strict_types=1);

namespace Chatom\Events\Channels;

use Chatom\Models\Channels\Channel;

/**
 * The fact that a channel was created (the creator and any initial members have
 * already been added). Side-effect listeners react to this, not to the act of
 * persisting the row.
 */
final class ChannelCreated
{
    public function __construct(
        public readonly Channel $channel,
    ) {}
}
