<?php

declare(strict_types=1);

namespace Chatom\Channels\Events;

use Chatom\Channels\Models\Channel;

/**
 * The fact that a channel was archived or unarchived (soft, via archived_at).
 * The $archived flag distinguishes the two directions so a single listener can
 * react to both.
 */
final readonly class ChannelArchived
{
    public function __construct(
        public Channel $channel,
        public bool $archived = true,
    ) {}
}
