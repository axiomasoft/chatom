<?php

declare(strict_types=1);

namespace Chatom\Outbox\Data;

final readonly class OutboxRecord
{
    /** @param array<string, mixed> $payload */
    public function __construct(
        public string $eventId,
        public string $event,
        public array $payload,
        public ?string $topic,
    ) {}
}
