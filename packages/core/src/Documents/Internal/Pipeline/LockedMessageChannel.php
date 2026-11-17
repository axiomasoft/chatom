<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Pipeline;

use Chatom\Channels\Models\Channel;
use Packman\Attributes\Internal;

#[Internal]
final readonly class LockedMessageChannel
{
    public function __construct(public Channel $channel, public ResolvedNode $node) {}
}
