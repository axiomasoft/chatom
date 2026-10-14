<?php

declare(strict_types=1);

namespace App\Chatom;

use Chatom\Actors\Data\ActorRef;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Chatom\Spaces\Data\SpaceId;

final class RecordingBroadcastDriver implements BroadcastDriver
{
    /** @var list<array{kind: string, target: string, event: string, payload: array<string, mixed>}> */
    public array $events = [];

    public function toChannel(SpaceId $space, string $channelId, string $event, array $payload): void
    {
        $this->events[] = ['kind' => 'channel', 'target' => $channelId, 'event' => $event, 'payload' => $payload];
    }

    public function toUser(ActorRef $actor, string $event, array $payload): void
    {
        $this->events[] = ['kind' => 'user', 'target' => (string) $actor, 'event' => $event, 'payload' => $payload];
    }

    public function toPresence(SpaceId $space, string $channelId, string $event, array $payload): void
    {
        $this->events[] = ['kind' => 'presence', 'target' => $channelId, 'event' => $event, 'payload' => $payload];
    }
}
