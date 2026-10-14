<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Outbox;

use Chatom\Outbox\Contracts\OutboxConsumer;
use Chatom\Outbox\Data\OutboxRecord;
use Chatom\Spaces\Space;

/** A third-party durable consumer: it records what the relay hands it and knows nothing of webhooks. */
final class AcmeOutboxConsumer implements OutboxConsumer
{
    /** @var list<string> */
    public static array $consumed = [];

    public function key(): string
    {
        return 'acme.outbox';
    }

    public function consume(Space $space, OutboxRecord $record): bool
    {
        self::$consumed[] = $space->getId().':'.$record->eventId;

        return true;
    }
}
