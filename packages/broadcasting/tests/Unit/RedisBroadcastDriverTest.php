<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Broadcasting\Internal\Drivers\RedisBroadcastDriver;
use Chatom\Realtime\Internal\DefaultChannelNamer;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Contracts\Redis\Factory as RedisFactory;

/**
 * Drives the real Redis broadcast driver with NO live Redis: the `redis` manager
 * the facade resolves is swapped for a Mockery double, so we assert the exact
 * pub/sub envelope the driver publishes — a JSON `{ event, data }` blob to the
 * private-/presence-prefixed channel name — without opening a socket.
 *
 * The driver resolves the connection through Redis::connection($connection), so a
 * mock Factory whose connection() returns a publish-spy is enough to capture the
 * call.
 */
function fakeRedis(?string $expectedConnection, string $expectedChannel, string $expectedJson): void
{
    $connection = Mockery::mock();
    $connection->shouldReceive('command')
        ->once()
        ->with('publish', [$expectedChannel, $expectedJson]);

    $factory = Mockery::mock(RedisFactory::class);
    $factory->shouldReceive('connection')
        ->once()
        ->with($expectedConnection)
        ->andReturn($connection);

    app()->instance('redis', $factory);
}

it('publishes toChannel as a JSON envelope on the private channel name', function (): void {
    fakeRedis(
        expectedConnection: null,
        expectedChannel: 'private-chatom.channel.ch-42',
        expectedJson: json_encode(['event' => 'message.created', 'data' => ['id' => 'm-7']]),
    );

    (new RedisBroadcastDriver(new DefaultChannelNamer))->toChannel(SpaceId::from('default'), 'ch-42', 'message.created', ['id' => 'm-7']);
});

it('publishes toUser as a JSON envelope on the private user channel name', function (): void {
    fakeRedis(
        expectedConnection: null,
        expectedChannel: 'private-chatom.user.user:99',
        expectedJson: json_encode(['event' => 'message.created', 'data' => ['id' => 'm-7']]),
    );

    (new RedisBroadcastDriver(new DefaultChannelNamer))->toUser(ActorRef::of('user', 99), 'message.created', ['id' => 'm-7']);
});

it('publishes toPresence as a JSON envelope on the presence channel name', function (): void {
    fakeRedis(
        expectedConnection: null,
        expectedChannel: 'presence-chatom.channel.ch-42',
        expectedJson: json_encode(['event' => 'user.typing', 'data' => ['user' => 'a6048cbd-ca02-ecd4-9376-1171122c6735']]),
    );

    (new RedisBroadcastDriver(new DefaultChannelNamer))->toPresence(SpaceId::from('default'), 'ch-42', 'user.typing', ['user' => 'a6048cbd-ca02-ecd4-9376-1171122c6735']);
});

it('publishes on the configured named connection', function (): void {
    fakeRedis(
        expectedConnection: 'broadcasting',
        expectedChannel: 'private-chatom.channel.ch-1',
        expectedJson: json_encode(['event' => 'e', 'data' => []]),
    );

    (new RedisBroadcastDriver(new DefaultChannelNamer, connection: 'broadcasting'))->toChannel(SpaceId::from('default'), 'ch-1', 'e', []);
});

it('publishes the channels of another space on space-qualified names', function (): void {
    fakeRedis(
        expectedConnection: null,
        expectedChannel: 'presence-chatom.space.forum.channel.ch-1',
        expectedJson: json_encode(['event' => 'e', 'data' => []]),
    );

    (new RedisBroadcastDriver(new DefaultChannelNamer))->toPresence(SpaceId::from('forum'), 'ch-1', 'e', []);
});
