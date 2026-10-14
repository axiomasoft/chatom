<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Drivers;

/** What the acme realtime and push drivers hand to the host's transport, as a Laravel event. */
final readonly class DeliveredFrame
{
    /** @param array<string, mixed> $payload */
    public function __construct(
        public string $transport,
        public string $channel,
        public string $event,
        public array $payload,
    ) {}
}
