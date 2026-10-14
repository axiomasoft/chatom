<?php

declare(strict_types=1);

namespace Chatom\Tests\Golden\Support;

use Chatom\Actors\Data\ActorRef;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Chatom\Spaces\Data\SpaceId;

final class GoldenBroadcastDriver implements BroadcastDriver
{
    public array $events = [];

    public function toChannel(SpaceId $space, string $channelId, string $event, array $payload): void
    {
        $this->events[$event][] = $payload;
    }

    public function toUser(ActorRef $actor, string $event, array $payload): void
    {
        $this->events[$event][] = $payload;
    }

    public function toPresence(SpaceId $space, string $channelId, string $event, array $payload): void
    {
        $this->events[$event][] = $payload;
    }
}
