<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Drivers;

use Chatom\Actors\Data\ActorRef;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Chatom\Realtime\Contracts\ChannelNamer;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Contracts\Events\Dispatcher;

/** Realtime fan-out on the channel names of the host's ChannelNamer, delivered as DeliveredFrame events. */
final readonly class BadgeBroadcastDriver implements BroadcastDriver
{
    public function __construct(private ChannelNamer $names, private Dispatcher $events) {}

    public function toChannel(SpaceId $chatSpace, string $chatChannel, string $eventName, array $data): void
    {
        $this->events->dispatch(new DeliveredFrame('broadcast', $this->names->channel($chatSpace, $chatChannel), $eventName, $data));
    }

    public function toUser(ActorRef $recipient, string $eventName, array $data): void
    {
        $this->events->dispatch(new DeliveredFrame('broadcast', $this->names->user($recipient), $eventName, $data));
    }

    public function toPresence(SpaceId $chatSpace, string $chatChannel, string $eventName, array $data): void
    {
        $this->events->dispatch(new DeliveredFrame('broadcast', $this->names->presence($chatSpace, $chatChannel), $eventName, $data));
    }
}
