<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\SeatOps;

use Chatom\Channels\Data\ChannelId;

final readonly class SeatPostCommand
{
    public function __construct(public ChannelId $channel) {}
}
