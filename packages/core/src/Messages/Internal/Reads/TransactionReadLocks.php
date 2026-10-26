<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Reads;

use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Messages\Contracts\MessageReadLocks;
use Chatom\Messages\Data\MessageReadLockScope;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Internal\Values;
use LogicException;

final readonly class TransactionReadLocks implements MessageReadLocks
{
    public function __construct(private ReadStorage $storage, private TransactionEpochs $epochs) {}

    public function forTransaction(SpaceId $space, array $channels): MessageReadLockScope
    {
        $ids = $this->ids($channels);
        $connection = $this->storage->transactions->connection($space);

        if ($connection->transactionLevel() < 1 || ! $connection->getPdo()->inTransaction() || $ids === []) {
            throw new LogicException('Read scopes require an existing matching transaction and nonempty channels.');
        }
        $rows = $this->storage->query($space, 'channels')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
        $snapshots = [];
        foreach ($rows as $row) {
            if ($row->deleted_at !== null) {
                throw ChannelNotFoundException::forMessage('A requested channel is deleted.');
            }
            $snapshots[] = SnapshotMapper::channel($space, Values::record((array) $row));
        }

        if (count($snapshots) !== count($ids)) {
            throw ChannelNotFoundException::forMessage('A requested channel is missing.');
        }

        return $this->epochs->issue($connection, $space, $snapshots);
    }

    public function assertValid(MessageReadLockScope $scope, SpaceId $space, array $channels): void
    {
        $ids = $this->ids($channels);
        $authority = $this->epochs->validate($scope);

        if ($authority['space']->value !== $space->value
            || $authority['connection'] !== $this->storage->transactions->connection($space)) {
            throw new LogicException('Foreign read scope space or connection.');
        }
        $covered = array_map(static fn ($snapshot): string => $snapshot->id->value, $authority['snapshots']);

        if (array_diff($ids, $covered) !== []) {
            throw new LogicException('Read lock scope does not cover the requested channels.');
        }
    }

    public function channelSnapshots(MessageReadLockScope $scope): array
    {
        $authority = $this->epochs->validate($scope);
        $this->assertValid($scope, $authority['space'], array_map(static fn ($snapshot): ChannelId => $snapshot->id, $authority['snapshots']));

        return $authority['snapshots'];
    }

    /**
     * @param  list<ChannelId>  $channels
     * @return list<string>
     */
    private function ids(array $channels): array
    {
        ReadInputs::bounded($channels, ChannelId::class);
        $ids = array_values(array_unique(array_map(static fn (ChannelId $channel): string => $channel->value, $channels)));
        sort($ids, SORT_STRING);

        return $ids;
    }
}
