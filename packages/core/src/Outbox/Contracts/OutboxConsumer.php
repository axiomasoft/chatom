<?php

declare(strict_types=1);

namespace Chatom\Outbox\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Outbox\Data\OutboxRecord;
use Chatom\Spaces\Space;

/** Records durable work inside the space transaction; side effects run after commit. */
#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
interface OutboxConsumer
{
    public function key(): string;

    public function consume(Space $space, OutboxRecord $record): bool;
}
