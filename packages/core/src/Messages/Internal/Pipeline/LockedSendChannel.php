<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Channels\Models\Channel;

/** The channel row LockChannel holds for the rest of the send transaction. */
final readonly class LockedSendChannel
{
    public function __construct(public Channel $channel) {}
}
