<?php

declare(strict_types=1);

namespace Chatom\Events\Channels;

use Chatom\Models\Channels\Channel;

/**
 * The fact that a channel was archived or unarchived (soft, via archived_at).
 * The $archived flag distinguishes the two directions so a single listener can
 * react to both.
 */
final class ChannelArchived
{
    public function __construct(
        public readonly Channel $channel,
        public readonly bool $archived = true,
    ) {}
}
