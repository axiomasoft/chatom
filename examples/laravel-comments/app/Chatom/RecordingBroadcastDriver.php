<?php

declare(strict_types=1);

namespace App\Chatom;

use Chatom\Realtime\Contracts\BroadcastDriver;

final class RecordingBroadcastDriver implements BroadcastDriver
{
    /** @var list<array{kind: string, target: string, event: string, payload: array<string, mixed>}> */
    public array $events = [];

    public function toChannel(string $channelId, string $event, array $payload): void
    {
        $this->events[] = ['kind' => 'channel', 'target' => $channelId, 'event' => $event, 'payload' => $payload];
    }

    public function toUser(string|int $userId, string $event, array $payload): void
    {
        $this->events[] = ['kind' => 'user', 'target' => (string) $userId, 'event' => $event, 'payload' => $payload];
    }

    public function toPresence(string $channelId, string $event, array $payload): void
    {
        $this->events[] = ['kind' => 'presence', 'target' => $channelId, 'event' => $event, 'payload' => $payload];
    }
}
