<?php

declare(strict_types=1);

namespace Chatom\Channels\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Channels\Models\Channel;

#[Spi(kind: SpiKind::Call, since: '1.0')]
interface ChannelLookup
{
    public function find(string $id, ?string $space = null): ?Channel;
}
