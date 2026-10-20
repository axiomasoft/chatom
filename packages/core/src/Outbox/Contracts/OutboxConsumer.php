<?php

declare(strict_types=1);

namespace Chatom\Outbox\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Outbox\Data\OutboxRecord;
use Chatom\Spaces\Space;

/**
 * Records durable work inside the space transaction; side effects run after commit.
 *
 * `consume()` runs inside the transaction of the space that holds the event, on the connection of the Space it is
 * handed. It may write rows of its own tables on that connection and nothing else: no network call, no queue push, no
 * file system access and no other connection, because the transaction can still roll back and a retry runs it again.
 * Work that must leave the database (a queue job, a broadcast) is represented by the rows written here and started
 * from `SpaceTransactions::afterCommit()`.
 *
 * Return `true` when durable work was recorded for the event (the event is then `fanned`), `false` when the event is
 * not for this consumer.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface OutboxConsumer
{
    public function key(): string;

    public function consume(Space $space, OutboxRecord $record): bool;
}
