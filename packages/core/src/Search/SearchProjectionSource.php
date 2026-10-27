<?php

declare(strict_types=1);

namespace Chatom\Search;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Internal\Reads\ReadStorage;
use Chatom\Messages\Internal\Reads\SnapshotMapper;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Internal\Values;
use Illuminate\Contracts\Container\Container;
use LogicException;

/** Current authoritative repair input. Locks channel before message; returns no ORM/query objects. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class SearchProjectionSource
{
    private ReadStorage $storage;

    public function __construct(private SpaceTransactions $transactions, Container $container)
    {
        $this->storage = Values::makeAs($container, ReadStorage::class, ReadStorage::class);
    }

    public function find(SpaceId $space, MessageId $id): ?MessageSnapshot
    {
        if ($this->transactions->connection($space)->transactionLevel() < 1) {
            throw new LogicException('SEARCH_PROJECTION_TRANSACTION_REQUIRED');
        }
        $channel = $this->storage->query($space, 'messages')->where('id', $id->value)->value('channel_id');

        if ($channel === null || $this->storage->query($space, 'channels')->where('id', $channel)->whereNull('deleted_at')->lockForUpdate()->first(['id']) === null) {
            return null;
        }
        $row = $this->storage->query($space, 'messages')->where('id', $id->value)->where('channel_id', $channel)->whereNull('deleted_at')->lockForUpdate()->first();

        return $row === null ? null : SnapshotMapper::message(Values::record((array) $row));
    }
}
