<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Chatom\Presence\Internal\Drivers\RedisPresenceStore;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Carbon;
use Mockery\MockInterface;

/**
 * Drives the real Redis presence store with NO live Redis: the injected Redis
 * Factory is a Mockery double whose connection() returns a command-spy, so we
 * assert the exact Redis commands the store issues — SETEX for touch, DEL
 * for forget, EXISTS for exists, GET for lastTouchedAt, KEYS for keys — all under
 * the fixed chatom:presence: namespace, without opening a socket.
 *
 * The full SQLite Feature suite cannot exercise this store (no Redis in CI); the
 * real Redis integration lives outside this set. Here we pin the command contract
 * via mocks.
 */
afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * Build a RedisPresenceStore whose lazily-resolved connection is the given
 * command-spy, asserting the connection name the factory is asked for.
 */
function presenceStoreOver(MockInterface $connection, ?string $expectedConnection = null): RedisPresenceStore
{
    $factory = Mockery::mock(RedisFactory::class);
    $factory->shouldReceive('connection')
        ->with($expectedConnection)
        ->andReturn($connection);

    return new RedisPresenceStore(redis: $factory, connection: $expectedConnection);
}

it('touch issues a namespaced SETEX carrying the touched-at timestamp', function (): void {
    Carbon::setTestNow('2026-06-29 12:00:00');

    $expectedTimestamp = (string) CarbonImmutable::now()->getTimestamp();

    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('command')
        ->once()
        ->with('setex', ['chatom:presence:presence:ch-1:u-1', 30, $expectedTimestamp]);

    presenceStoreOver($connection)->touch('presence:ch-1:u-1', 30);
});

it('forget issues a namespaced DEL', function (): void {
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('command')
        ->once()
        ->with('del', ['chatom:presence:presence:ch-1:u-1']);

    presenceStoreOver($connection)->forget('presence:ch-1:u-1');
});

it('exists issues a namespaced EXISTS and reports a hit as present', function (): void {
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('command')
        ->once()
        ->with('exists', ['chatom:presence:presence:ch-1:u-1'])
        ->andReturn(1);

    expect(presenceStoreOver($connection)->exists('presence:ch-1:u-1'))->toBeTrue();
});

it('exists reports a miss as absent', function (): void {
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('command')
        ->once()
        ->with('exists', ['chatom:presence:presence:ch-1:u-1'])
        ->andReturn(0);

    expect(presenceStoreOver($connection)->exists('presence:ch-1:u-1'))->toBeFalse();
});

it('keys issues a namespaced SCAN loop and strips the namespace from the results', function (): void {
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('command')
        ->once()
        ->with('scan', [0, ['match' => 'chatom:presence:presence:ch-1:*', 'count' => 200]])
        ->andReturn([
            '12',
            ['chatom:presence:presence:ch-1:u-1'],
        ]);
    $connection->shouldReceive('command')
        ->once()
        ->with('scan', [12, ['match' => 'chatom:presence:presence:ch-1:*', 'count' => 200]])
        ->andReturn([
            '0',
            ['chatom:presence:presence:ch-1:u-2'],
        ]);

    expect(presenceStoreOver($connection)->keys('presence:ch-1:*'))
        ->toBe(['presence:ch-1:u-1', 'presence:ch-1:u-2']);
});

it('existsMany issues a batched MGET and maps presence keys cleanly', function (): void {
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('command')
        ->once()
        ->with('mget', [['chatom:presence:online:u-1', 'chatom:presence:online:u-2']])
        ->andReturn(['1700000000', null]);

    expect(presenceStoreOver($connection)->existsMany(['online:u-1', 'online:u-2']))
        ->toBe(['online:u-1' => true, 'online:u-2' => false]);
});

it('touchIfAbsent issues an atomic Lua eval and returns transition state', function (): void {
    Carbon::setTestNow('2026-06-29 12:00:00');
    $expectedTimestamp = (string) CarbonImmutable::now()->getTimestamp();

    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('command')
        ->once()
        ->withArgs(static fn (string $method, array $args): bool => $method === 'eval'
            && $args[1] === 1
            && $args[2] === 'chatom:presence:online:u-1'
            && $args[3] === 30
            && $args[4] === $expectedTimestamp)
        ->andReturn(1);

    expect(presenceStoreOver($connection)->touchIfAbsent('online:u-1', 30))->toBeTrue();
});

it('lastTouchedAt issues a namespaced GET and parses the stored timestamp', function (): void {
    $timestamp = CarbonImmutable::create(2026, 6, 29, 12, 0, 0)->getTimestamp();

    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('command')
        ->once()
        ->with('get', ['chatom:presence:presence:ch-1:u-1'])
        ->andReturn((string) $timestamp);

    $touchedAt = presenceStoreOver($connection)->lastTouchedAt('presence:ch-1:u-1');

    expect($touchedAt)->toBeInstanceOf(CarbonInterface::class)
        ->and($touchedAt->getTimestamp())->toBe($timestamp);
});

it('lastTouchedAt returns null when the key is absent', function (): void {
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('command')
        ->once()
        ->with('get', ['chatom:presence:presence:ch-1:u-1'])
        ->andReturn(null);

    expect(presenceStoreOver($connection)->lastTouchedAt('presence:ch-1:u-1'))->toBeNull();
});

it('lastTouchedAt treats a phpredis miss as absent', function (): void {
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('command')
        ->once()
        ->with('get', ['chatom:presence:presence:ch-1:u-1'])
        ->andReturn(false);

    expect(presenceStoreOver($connection)->lastTouchedAt('presence:ch-1:u-1'))->toBeNull();
});

it('resolves the connection lazily and only when a command runs', function (): void {
    // Building the store must not touch the factory at all — the connection is
    // resolved per command, so a store that never runs an operation never asks
    // for a connection (mirrors the docblock: presenceStore('redis') resolves
    // even where no live Redis is reachable).
    $factory = Mockery::mock(RedisFactory::class);
    $factory->shouldNotReceive('connection');

    new RedisPresenceStore(redis: $factory);

    expect(true)->toBeTrue();
});

it('routes commands to the configured named connection', function (): void {
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('command')
        ->once()
        ->with('del', ['chatom:presence:presence:ch-1:u-1']);

    presenceStoreOver($connection, expectedConnection: 'presence')->forget('presence:ch-1:u-1');
});
