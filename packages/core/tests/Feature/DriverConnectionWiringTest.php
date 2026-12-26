<?php

declare(strict_types=1);

use Chatom\ChatManager;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as LaravelCacheRepository;
use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Broadcast;

it('wires chatom.broadcasting.redis_connection into the redis broadcast driver and defaults to null', function (?string $configuredConnection): void {
    $expectedJson = json_encode(['event' => 'message.created', 'data' => ['id' => 'm-1']], JSON_THROW_ON_ERROR);

    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('command')
        ->once()
        ->with('eval', ['return redis.call("publish", ARGV[1], ARGV[2])', 0, 'private-chatom.channel.ch-1', $expectedJson]);

    $redis = Mockery::mock(RedisFactory::class);
    $redis->shouldReceive('connection')
        ->once()
        ->with($configuredConnection)
        ->andReturn($connection);
    app()->instance(RedisFactory::class, $redis);

    ChatomConfig::override([
        'chatom.drivers.broadcast' => 'redis',
        'chatom.broadcasting.redis_connection' => $configuredConnection,
    ]);

    app(ChatManager::class)
        ->broadcastDriver('redis')
        ->toChannel(SpaceId::from('default'), 'ch-1', 'message.created', ['id' => 'm-1']);
})->with([
    'named connection' => ['pubsub'],
    'default connection' => [null],
]);

it('wires chatom.broadcasting.echo_connection via ->via() on the echo broadcast driver and falls back to default when null', function (): void {
    $defaultCaptured = [];
    $namedCaptured = [];

    $makeSpy = static fn (array &$bucket): Broadcaster => new class($bucket) implements Broadcaster
    {
        /** @param array<int, array{channels: list<string>, event: string}> $bucket */
        public function __construct(public array &$bucket) {}

        public function auth($request): void {}

        public function validAuthenticationResponse($request, $result): void {}

        public function broadcast(array $channels, $event, array $payload = []): void
        {
            $this->bucket[] = [
                'channels' => array_values(array_map(static fn ($ch): string => (string) $ch, $channels)),
                'event' => (string) $event,
            ];
        }
    };

    $defaultSpy = $makeSpy($defaultCaptured);
    $namedSpy = $makeSpy($namedCaptured);

    Broadcast::extend('spy-default', static fn (): Broadcaster => $defaultSpy);
    Broadcast::extend('spy-named', static fn (): Broadcaster => $namedSpy);
    config()->set('broadcasting.connections.spy-default', ['driver' => 'spy-default']);
    config()->set('broadcasting.connections.spy-named', ['driver' => 'spy-named']);
    config()->set('broadcasting.default', 'spy-default');

    ChatomConfig::override([
        'chatom.drivers.broadcast' => 'echo',
        'chatom.broadcasting.echo_connection' => 'spy-named',
    ]);

    app(ChatManager::class)
        ->broadcastDriver('echo')
        ->toChannel(SpaceId::from('default'), 'ch-9', 'message.created', ['id' => 'm-9']);

    expect($namedCaptured)->toHaveCount(1)
        ->and($namedCaptured[0]['channels'])->toBe(['private-chatom.channel.ch-9'])
        ->and($defaultCaptured)->toBe([]);

    ChatomConfig::override([
        'chatom.drivers.broadcast' => 'echo',
        'chatom.broadcasting.echo_connection' => null,
    ]);

    app(ChatManager::class)
        ->broadcastDriver('echo')
        ->toPresence(SpaceId::from('default'), 'ch-9', 'typing.started', []);

    expect($defaultCaptured)->toHaveCount(1)
        ->and($defaultCaptured[0]['channels'])->toBe(['presence-chatom.channel.ch-9']);
});

it('wires chatom.presence.redis_connection into the redis presence store and defaults to null', function (?string $configuredConnection): void {
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('command')
        ->once()
        ->with('exists', ['chatom:presence:online:user:1'])
        ->andReturn(1);

    $redis = Mockery::mock(RedisFactory::class);
    $redis->shouldReceive('connection')
        ->once()
        ->with($configuredConnection)
        ->andReturn($connection);
    app()->instance(RedisFactory::class, $redis);

    ChatomConfig::override([
        'chatom.drivers.presence' => 'redis',
        'chatom.presence.redis_connection' => $configuredConnection,
    ]);

    $exists = app(ChatManager::class)
        ->presenceStore('redis')
        ->exists('online:user:1');

    expect($exists)->toBeTrue();
})->with([
    'named connection' => ['presence-redis'],
    'default connection' => [null],
]);

it('wires chatom.presence.cache_store via CacheFactory::store() and falls back to default cache repository when null', function (): void {
    $namedRepo = new LaravelCacheRepository(new ArrayStore);
    $defaultRepo = new LaravelCacheRepository(new ArrayStore);

    $cacheFactory = Mockery::mock(CacheFactory::class);
    $cacheFactory->shouldReceive('store')
        ->once()
        ->with('presence-cache')
        ->andReturn($namedRepo);
    app()->instance(CacheFactory::class, $cacheFactory);
    app()->instance(CacheRepository::class, $defaultRepo);

    ChatomConfig::override([
        'chatom.drivers.presence' => 'cache',
        'chatom.presence.cache_store' => 'presence-cache',
    ]);

    $namedStore = app(ChatManager::class)->presenceStore('cache');
    $namedStore->touch('user:42', 30);

    expect($namedRepo->has('chatom:presence:user:42'))->toBeTrue()
        ->and($defaultRepo->has('chatom:presence:user:42'))->toBeFalse();

    ChatomConfig::override([
        'chatom.drivers.presence' => 'cache',
        'chatom.presence.cache_store' => null,
    ]);

    $defaultStore = app(ChatManager::class)->presenceStore('cache');
    $defaultStore->touch('user:99', 30);

    expect($defaultRepo->has('chatom:presence:user:99'))->toBeTrue()
        ->and($namedRepo->has('chatom:presence:user:99'))->toBeFalse();
});
