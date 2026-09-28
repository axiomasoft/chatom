<?php

declare(strict_types=1);

namespace Chatom\Tests\Golden\Support;

use Chatom\Realtime\Contracts\BroadcastDriver;

final class GoldenBroadcastDriver implements BroadcastDriver
{
    public array $events = [];

    public function toChannel(string $channelId, string $event, array $payload): void
    {
        $this->events[$event][] = $payload;
    }

    public function toUser(string|int $userId, string $event, array $payload): void
    {
        $this->events[$event][] = $payload;
    }

    public function toPresence(string $channelId, string $event, array $payload): void
    {
        $this->events[$event][] = $payload;
    }
}
