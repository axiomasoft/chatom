<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Broadcasting\Internal\Drivers\LaravelEchoBroadcastDriver;
use Chatom\Realtime\Contracts\ChannelNamer;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Queue;

/**
 * Drives the real Echo broadcast driver through Laravel's broadcasting stack with
 * NO live transport: a custom spy broadcaster connection records every fan-out so
 * we can assert the channel naming / event / payload envelope the driver builds,
 * and the plain `null` connection proves the calls never throw. The driver only
 * names channels + payload; chatom owns no socket layer.
 *
 * Channel naming under test (the Broadcast facade prepends private-/presence-):
 *   - toChannel  -> private  chatom.channel.{channelId} (default space) | chatom.space.{space}.channel.{channelId}
 *   - toUser     -> private  chatom.user.{type}:{id}
 *   - toPresence -> presence as toChannel
 */
function echoDriver(): LaravelEchoBroadcastDriver
{
    return new LaravelEchoBroadcastDriver(app(ChannelNamer::class));
}

/**
 * @return array<int, array{channels: array<int, string>, event: string, payload: array<string, mixed>}>
 */
function captureBroadcasts(Closure $work): array
{
    $captured = [];

    $spy = new class($captured) implements Broadcaster
    {
        /**
         * @param  array<int, array{channels: array<int, string>, event: string, payload: array<string, mixed>}>  $captured
         */
        public function __construct(public array &$captured) {}

        public function auth($request) {}

        public function validAuthenticationResponse($request, $result) {}

        public function broadcast(array $channels, $event, array $payload = [])
        {
            $this->captured[] = [
                'channels' => array_map(static fn ($channel): string => (string) $channel, $channels),
                'event' => $event,
                'payload' => $payload,
            ];
        }
    };

    Broadcast::extend('chatom-spy', static fn (): Broadcaster => $spy);
    config()->set('broadcasting.connections.chatom-spy', ['driver' => 'chatom-spy']);
    config()->set('broadcasting.default', 'chatom-spy');

    $work();

    return $captured;
}

it('does not throw when fanning out on the null broadcast connection', function (): void {
    config()->set('broadcasting.default', 'null');

    $driver = echoDriver();

    $driver->toChannel(SpaceId::from('default'), 'ch-1', 'message.created', ['id' => 'm-1']);
    $driver->toUser(ActorRef::of('user', 'a6048cbd-ca02-ecd4-9376-1171122c6735'), 'message.created', ['id' => 'm-1']);
    $driver->toUser(ActorRef::of('user', 7), 'message.created', ['id' => 'm-1']);
    $driver->toPresence(SpaceId::from('default'), 'ch-1', 'user.typing', ['user' => 'a6048cbd-ca02-ecd4-9376-1171122c6735']);

    expect(true)->toBeTrue();
});

it('broadcasts toChannel on a private chatom channel with the event and payload', function (): void {
    $captured = captureBroadcasts(function (): void {
        echoDriver()->toChannel(SpaceId::from('default'), 'ch-42', 'message.created', ['id' => 'm-7']);
    });

    expect($captured)->toHaveCount(1)
        ->and($captured[0]['channels'])->toBe(['private-chatom.channel.ch-42'])
        ->and($captured[0]['event'])->toBe('message.created')
        ->and($captured[0]['payload'])->toMatchArray(['id' => 'm-7']);
});

it('broadcasts toUser on a private chatom user channel', function (): void {
    $captured = captureBroadcasts(function (): void {
        echoDriver()->toUser(ActorRef::of('user', 99), 'message.created', ['id' => 'm-7']);
    });

    expect($captured)->toHaveCount(1)
        ->and($captured[0]['channels'])->toBe(['private-chatom.user.user:99'])
        ->and($captured[0]['event'])->toBe('message.created');
});

it('sends persistent broadcasts before returning even when the Laravel queue is asynchronous', function (): void {
    config()->set('queue.default', 'database');
    Queue::fake();
    $captured = captureBroadcasts(function (): void {
        echoDriver()->toChannel(SpaceId::from('default'), 'ch-42', 'chatom.message.created', ['id' => 'stable']);
        echoDriver()->toUser(ActorRef::of('user', 'reader'), 'chatom.viewer.read', ['id' => 'stable-read']);
    });
    expect($captured)->toHaveCount(2)
        ->and($captured[0]['payload']['id'])->toBe('stable')
        ->and($captured[1]['payload']['id'])->toBe('stable-read');
    Queue::assertNothingPushed();
});

it('broadcasts toPresence on a presence chatom channel', function (): void {
    $captured = captureBroadcasts(function (): void {
        echoDriver()->toPresence(SpaceId::from('default'), 'ch-42', 'user.typing', ['user' => 'a6048cbd-ca02-ecd4-9376-1171122c6735']);
    });

    expect($captured)->toHaveCount(1)
        ->and($captured[0]['channels'])->toBe(['presence-chatom.channel.ch-42'])
        ->and($captured[0]['event'])->toBe('user.typing')
        ->and($captured[0]['payload'])->toMatchArray(['user' => 'a6048cbd-ca02-ecd4-9376-1171122c6735']);
});

it('names the channels of another space after the space, and keeps the actor type in the user channel', function (): void {
    $captured = captureBroadcasts(function (): void {
        echoDriver()->toChannel(SpaceId::from('forum'), 'ch-42', 'message.created', ['id' => 'm-7']);
        echoDriver()->toPresence(SpaceId::from('forum'), 'ch-42', 'user.typing', []);
        echoDriver()->toUser(ActorRef::of('agent', 'bot-1'), 'viewer.read', []);
    });

    expect(array_column($captured, 'channels'))->toBe([
        ['private-chatom.space.forum.channel.ch-42'],
        ['presence-chatom.space.forum.channel.ch-42'],
        ['private-chatom.user.agent:bot-1'],
    ]);
});
