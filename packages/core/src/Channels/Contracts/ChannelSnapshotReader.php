<?php

declare(strict_types=1);

namespace Chatom\Channels\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\ChannelSnapshot;
use Chatom\Spaces\Data\SpaceId;

#[Spi(kind: SpiKind::Call, since: '1.0')]
interface ChannelSnapshotReader
{
    public function find(SpaceId $space, ChannelId $id): ?ChannelSnapshot;
}
