<?php

declare(strict_types=1);

namespace Chatom\Outbox\Contracts;

use Chatom\Outbox\Data\OutboxRecord;
use Chatom\Spaces\Panel;

/** Records durable work inside the panel transaction; side effects run after commit. */
interface OutboxConsumer
{
    public function key(): string;

    public function consume(Panel $panel, OutboxRecord $record): bool;
}
