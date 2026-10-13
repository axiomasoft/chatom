<?php

declare(strict_types=1);

namespace Chatom\Outbox\Data;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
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
