<?php

declare(strict_types=1);

use Chatom\Attachments\Internal\Drivers\FlysystemStorageDriver;
use Chatom\Broadcasting\Internal\Drivers\LaravelEchoBroadcastDriver;
use Chatom\Broadcasting\Internal\Drivers\RedisBroadcastDriver;
use Chatom\ChatManager;
use Chatom\Presence\Internal\Drivers\RedisPresenceStore;
use Chatom\Search\Internal\Drivers\DatabaseSearchDriver;

pest()->group('database-free');

/**
 * Resolution of the real (non-Null) built-in drivers through the ChatManager
 * registry: echo/redis broadcast, flysystem storage, database search,
 * redis presence. Mirrors ChatManagerTest, which already covers the Null/Array/
 * Cache built-ins — here the registry must hand back the production
 * implementations, cache them per type+name, and still fail fast on names it does
 * not know about.
 *
 * No live Redis is required: RedisPresenceStore resolves its connection lazily,
 * so building it via the factory never opens a socket (see its docblock).
 */
function makeRealChatManager(): ChatManager
{
    return app(ChatManager::class);
}

it('resolves the echo broadcast driver by explicit name', function (): void {
    expect(makeRealChatManager()->broadcastDriver('echo'))->toBeInstanceOf(LaravelEchoBroadcastDriver::class);
});

it('resolves the redis broadcast driver by explicit name', function (): void {
    expect(makeRealChatManager()->broadcastDriver('redis'))->toBeInstanceOf(RedisBroadcastDriver::class);
});

it('resolves the flysystem storage driver by explicit name', function (): void {
    expect(makeRealChatManager()->storageDriver('flysystem'))->toBeInstanceOf(FlysystemStorageDriver::class);
});

it('resolves the database search driver by explicit name', function (): void {
    expect(makeRealChatManager()->searchDriver('database'))->toBeInstanceOf(DatabaseSearchDriver::class);
});

it('resolves the redis presence store by explicit name without opening a socket', function (): void {
    expect(makeRealChatManager()->presenceStore('redis'))->toBeInstanceOf(RedisPresenceStore::class);
});

it('caches each resolved real driver and returns the same instance for the same type+name', function (): void {
    $manager = makeRealChatManager();

    expect($manager->broadcastDriver('echo'))->toBe($manager->broadcastDriver('echo'))
        ->and($manager->broadcastDriver('redis'))->toBe($manager->broadcastDriver('redis'))
        ->and($manager->storageDriver('flysystem'))->toBe($manager->storageDriver('flysystem'))
        ->and($manager->searchDriver('database'))->toBe($manager->searchDriver('database'))
        ->and($manager->presenceStore('redis'))->toBe($manager->presenceStore('redis'));
});

it('distinguishes the echo and redis broadcast built-ins', function (): void {
    $manager = makeRealChatManager();

    expect($manager->broadcastDriver('echo'))->not->toBe($manager->broadcastDriver('redis'));
});

it('still fails fast on an unknown broadcast driver name alongside the real built-ins', function (): void {
    makeRealChatManager()->broadcastDriver('pusher-saas');
})->throws(InvalidArgumentException::class, 'Chatom [broadcast] driver [pusher-saas] is not registered');

it('still fails fast on an unknown presence store name alongside the real built-ins', function (): void {
    makeRealChatManager()->presenceStore('memcached');
})->throws(InvalidArgumentException::class, 'Chatom [presence] driver [memcached] is not registered');
