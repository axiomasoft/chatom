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
use InvalidArgumentException;
use Packman\Attributes\Internal;

#[Internal]
final readonly class SqlChannelSnapshots implements ChannelSnapshotReader
{
    public function __construct(private ReadStorage $storage) {}

    private function validateIds(mixed $ids): void
    {
        if (! is_array($ids) || ! array_is_list($ids) || array_any($ids, static fn (mixed $id): bool => ! $id instanceof ChannelId)) {
            throw new InvalidArgumentException('Channel snapshot batch requires a list of ChannelId values.');
        }
    }

    public function find(SpaceId $space, ChannelId $id): ?ChannelSnapshot
    {
        $row = $this->storage->query($space, 'channels')->where('id', $id->value)->whereNull('deleted_at')->first();

        return $row === null ? null : SnapshotMapper::channel($space, Values::record((array) $row));
    }

    /**
     * @return list<ChannelSnapshot> */
    public function findMany(SpaceId $space, array $ids): array
    {
        $this->validateIds($ids);

        if (count($ids) > 100) {
            throw new InvalidArgumentException('Channel snapshot batch requires at most 100 ChannelId values.');
        }

        if ($ids === []) {
            return [];
        }
        $keys = array_values(array_unique(array_map(static fn (ChannelId $id): string => $id->value, $ids)));
        $rows = $this->storage->query($space, 'channels')->whereIn('id', $keys)->whereNull('deleted_at')->get()->keyBy('id');
        $result = [];
        foreach ($keys as $key) {
            if (isset($rows[$key])) {
                $result[] = SnapshotMapper::channel($space, Values::record((array) $rows[$key]));
            }
        }

        return $result;
    }
}
