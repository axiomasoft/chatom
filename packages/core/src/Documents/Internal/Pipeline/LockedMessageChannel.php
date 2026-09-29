<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Pipeline;

use Chatom\Channels\Models\Channel;

final readonly class LockedMessageChannel
{
    public function __construct(public Channel $channel, public ResolvedNode $node) {}
}
