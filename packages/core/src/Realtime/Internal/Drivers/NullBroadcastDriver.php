<?php

declare(strict_types=1);

namespace Chatom\Realtime\Internal\Drivers;

use Chatom\Realtime\Contracts\BroadcastDriver;

/**
 * No-op realtime transport. Swallows every fan-out so the domain runs without a
 * WebSocket gateway — used in tests, CI, and "no realtime" deployments. Unlike
 * storage, broadcasting is best-effort by design, so silence is correct here.
 */
final class NullBroadcastDriver implements BroadcastDriver
{
    public function toChannel(string $channelId, string $event, array $payload): void
    {
        // Intentionally no-op: no realtime transport configured.
    }

    public function toUser(string|int $userId, string $event, array $payload): void
    {
        // Intentionally no-op: no realtime transport configured.
    }

    public function toPresence(string $channelId, string $event, array $payload): void
    {
        // Intentionally no-op: no realtime transport configured.
    }
}
