<?php

declare(strict_types=1);

namespace Chatom\Realtime\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;

/**
 * Transport-agnostic realtime fan-out. Swappable per environment: Null for
 * tests/CI, Echo by default, Redis, or a SaaS WebSocket gateway.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface BroadcastDriver
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function toChannel(string $channelId, string $event, array $payload): void;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function toUser(string|int $userId, string $event, array $payload): void;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function toPresence(string $channelId, string $event, array $payload): void;
}
