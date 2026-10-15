<?php

declare(strict_types=1);

use Chatom\ChatManager;
use Chatom\Configuration\Data\DriverSettings;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Messages\Internal\Drivers\NullSearchDriver;
use Chatom\Notifications\Internal\Drivers\NullPushDriver;
use Chatom\Presence\Internal\Drivers\CachePresenceStore;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Chatom\Realtime\Internal\Drivers\ArrayPresenceStore;
use Chatom\Realtime\Internal\Drivers\NullBroadcastDriver;
use Chatom\Storage\Internal\Drivers\NullStorageDriver;
use Chatom\Testkit\DriverTesting;

function makeChatManager(): ChatManager
{
    return new ChatManager(container: app(), drivers: app(DriverSettings::class));
}

it('resolves the null broadcast driver by explicit name', function (): void {
    expect(makeChatManager()->broadcastDriver('null'))->toBeInstanceOf(NullBroadcastDriver::class);
});

it('resolves the null storage driver by explicit name', function (): void {
    expect(makeChatManager()->storageDriver('null'))->toBeInstanceOf(NullStorageDriver::class);
});

it('resolves the null push driver by explicit name', function (): void {
    expect(makeChatManager()->pushDriver('null'))->toBeInstanceOf(NullPushDriver::class);
});

it('resolves the null search driver by explicit name', function (): void {
    expect(makeChatManager()->searchDriver('null'))->toBeInstanceOf(NullSearchDriver::class);
});

it('resolves the array presence store by explicit name', function (): void {
    expect(makeChatManager()->presenceStore('array'))->toBeInstanceOf(ArrayPresenceStore::class);
});

it('resolves the cache presence store by explicit name', function (): void {
    expect(app(ChatManager::class)->presenceStore('cache'))->toBeInstanceOf(CachePresenceStore::class);
});

it('caches a resolved driver and returns the same instance for the same type+name', function (): void {
    $manager = makeChatManager();

    expect($manager->broadcastDriver('null'))->toBe($manager->broadcastDriver('null'));
});

it('caches each type+name pair independently', function (): void {
    $manager = app(ChatManager::class);

    $array = $manager->presenceStore('array');
    $cache = $manager->presenceStore('cache');

    expect($manager->presenceStore('array'))->toBe($array)
        ->and($manager->presenceStore('cache'))->toBe($cache)
        ->and($array)->not->toBe($cache);
});

it('registers and resolves a custom driver through a plugin', function (): void {
    $manager = makeChatManager();
    $custom = new NullBroadcastDriver;

    DriverTesting::register(app(), 'broadcast', 'spy', static fn (): BroadcastDriver => $custom);

    expect($manager->broadcastDriver('spy'))->toBe($custom);
});

it('fails fast when an unknown driver name is requested', function (): void {
    makeChatManager()->broadcastDriver('pusher-saas');
})->throws(InvalidArgumentException::class, 'Chatom [broadcast] driver [pusher-saas] is not registered');

it('fails fast for an unknown storage driver name', function (): void {
    makeChatManager()->storageDriver('s3-glacier');
})->throws(InvalidArgumentException::class, 'Chatom [storage] driver [s3-glacier] is not registered');

it('resolves the configured driver name when none is passed explicitly', function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');

    expect(makeChatManager()->broadcastDriver())->toBeInstanceOf(NullBroadcastDriver::class);
});

it('prefers an explicit name over the configured driver', function (): void {
    ChatomConfig::set('chatom.drivers.presence', 'array');

    expect(app(ChatManager::class)->presenceStore('cache'))->toBeInstanceOf(CachePresenceStore::class);
});

it('keeps the array store until the host names the cache driver', function (): void {
    ChatomConfig::set('chatom.drivers.presence', 'array');
    expect(makeChatManager()->presenceStore())->not->toBeInstanceOf(CachePresenceStore::class);

    ChatomConfig::set('chatom.drivers.presence', 'cache');
    expect(makeChatManager()->presenceStore())->toBeInstanceOf(CachePresenceStore::class);
});

it('fails fast when the configured driver name is not registered', function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'pusher-saas');

    makeChatManager()->broadcastDriver();
})->throws(InvalidArgumentException::class, 'Chatom [broadcast] driver [pusher-saas] is not registered');

it('fails fast when no driver is configured for the type', function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', '');

    makeChatManager()->broadcastDriver();
})->throws(InvalidConfigurationException::class, 'chatom.drivers.broadcast: must not be empty');
