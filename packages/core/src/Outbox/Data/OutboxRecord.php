<?php

declare(strict_types=1);

namespace Chatom\Outbox\Data;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Documents\Internal\ImmutableJson;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class OutboxRecord
{
    /** @param array<string, mixed> $payload */
    public function __construct(
        public string $eventId,
        public string $event,
        array $payload,
        public ?string $topic,
    ) {
        $this->payload = ImmutableJson::object($payload);
    }

    /** @var array<string, mixed> */
    public array $payload;
}
