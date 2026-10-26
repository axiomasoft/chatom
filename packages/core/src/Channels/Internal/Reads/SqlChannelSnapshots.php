<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Reads;

use Chatom\Channels\Contracts\ChannelSnapshotReader;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\ChannelSnapshot;
use Chatom\Messages\Internal\Reads\ReadStorage;
use Chatom\Messages\Internal\Reads\SnapshotMapper;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Internal\Values;

final readonly class SqlChannelSnapshots implements ChannelSnapshotReader
{
    public function __construct(private ReadStorage $storage) {}

    public function find(SpaceId $space, ChannelId $id): ?ChannelSnapshot
    {
        $row = $this->storage->query($space, 'channels')->where('id', $id->value)->whereNull('deleted_at')->first();

        return $row === null ? null : SnapshotMapper::channel($space, Values::record((array) $row));
    }
}
