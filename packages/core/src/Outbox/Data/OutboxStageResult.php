<?php

declare(strict_types=1);

namespace Chatom\Outbox\Data;

final readonly class OutboxStageResult
{
    /** @param list<string> $consumers */
    public function __construct(
        public string $eventId,
        public string $status,
        public bool $replayed,
        public array $consumers,
    ) {}
}
