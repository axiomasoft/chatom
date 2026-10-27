<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Broadcasting\Internal\Services\RealtimeOutboxFanout;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Outbox\Data\OutboxRecord;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Testkit\DriverTesting;

function fanoutRecord(): OutboxRecord
{
    return new OutboxRecord(
        eventId: 'evt-hidden',
        event: OutboxEvent::MessageHidden->value,
        payload: ['id' => 'm-1', 'status' => 'hidden'],
        topic: 'channel-1',
    );
}

it('does not claim a fan-out while the broadcast driver is null', function (): void {
    $space = app(SpaceDefinitions::class)->default();

    expect(app(RealtimeOutboxFanout::class)->consume($space, fanoutRecord()))->toBeFalse();
});

it('publishes the legacy hint without claiming durable fanout when a driver is selected', function (): void {
    $spy = new stdClass;
    $spy->events = [];
    DriverTesting::register(app(), 'broadcast', 'spy', static fn (): BroadcastDriver => new class($spy) implements BroadcastDriver
    {
        public function __construct(private readonly stdClass $spy) {}

        public function toChannel(SpaceId $space, string $channelId, string $event, array $payload): void
        {
            $this->spy->events[] = $event;
        }

        public function toUser(ActorRef $actor, string $event, array $payload): void {}

        public function toPresence(SpaceId $space, string $channelId, string $event, array $payload): void {}
    });
    ChatomConfig::set('chatom.drivers.broadcast', 'spy');
    $space = app(SpaceDefinitions::class)->default();

    expect(app(RealtimeOutboxFanout::class)->consume($space, fanoutRecord()))->toBeFalse()
        ->and($spy->events)->toBe(['chatom.message.hidden']);
});
