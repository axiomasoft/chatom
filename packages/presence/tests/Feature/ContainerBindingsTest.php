<?php

declare(strict_types=1);

use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Channels\Data\ChannelTypeDefinition;
use Chatom\ChatManager;
use Chatom\Presence\Internal\Drivers\CachePresenceStore;
use Chatom\Realtime\Internal\Drivers\NullBroadcastDriver;
use Chatom\Schema\IdStrategyResolver;
use Chatom\Spaces\Internal\Services\SpaceTableResolver;
use Chatom\Spaces\Internal\SpaceRegistry;

/*
|--------------------------------------------------------------------------
| Singletons — one shared instance per app
|--------------------------------------------------------------------------
| The provider binds ChatManager / ChannelTypeRegistry / IdStrategyResolver /
| SpaceRegistry as singletons, so repeated resolution must return the very
| same object (cached driver registry, hydrated read-only registries).
*/

it('resolves ChatManager as a singleton', function (): void {
    expect(app(ChatManager::class))->toBe(app(ChatManager::class));
});

it('resolves ChannelTypeRegistry as a singleton', function (): void {
    expect(app(ChannelTypeRegistry::class))->toBe(app(ChannelTypeRegistry::class));
});

it('resolves IdStrategyResolver as a singleton', function (): void {
    expect(app(IdStrategyResolver::class))->toBe(app(IdStrategyResolver::class));
});

it('resolves SpaceRegistry as a singleton', function (): void {
    expect(app(SpaceRegistry::class))->toBe(app(SpaceRegistry::class));
});

it('resolves SpaceTableResolver from the container', function (): void {
    expect(app(SpaceTableResolver::class))->toBeInstanceOf(SpaceTableResolver::class);
});

/*
|--------------------------------------------------------------------------
| ChannelTypeRegistry — hydrated from config presets
|--------------------------------------------------------------------------
*/

it('hydrates the channel-type registry from the config presets', function (): void {
    $registry = app(ChannelTypeRegistry::class);

    expect($registry->has('messaging'))->toBeTrue()
        ->and($registry->has('team'))->toBeTrue()
        ->and($registry->has('support'))->toBeTrue();
});

it('exposes channel-type definitions through the container registry', function (): void {
    expect(app(ChannelTypeRegistry::class)->get('messaging'))
        ->toBeInstanceOf(ChannelTypeDefinition::class);
});

/*
|--------------------------------------------------------------------------
| ChatManager — works when resolved from the container
|--------------------------------------------------------------------------
*/

it('resolves the cache presence store via the container-bound manager', function (): void {
    expect(app(ChatManager::class)->presenceStore('cache'))
        ->toBeInstanceOf(CachePresenceStore::class);
});

it('resolves the null broadcast driver via the container-bound manager', function (): void {
    expect(app(ChatManager::class)->broadcastDriver('null'))
        ->toBeInstanceOf(NullBroadcastDriver::class);
});
