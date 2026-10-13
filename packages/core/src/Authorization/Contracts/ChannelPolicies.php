<?php

declare(strict_types=1);

namespace Chatom\Authorization\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Authorization\Policies\ChannelPolicy;
use Chatom\Channels\Models\Channel;

#[Spi(kind: SpiKind::Call, since: '1.0')]
interface ChannelPolicies
{
    public function forChannel(Channel $channel): ChannelPolicy;
}
