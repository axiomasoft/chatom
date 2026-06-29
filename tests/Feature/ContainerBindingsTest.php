<?php

declare(strict_types=1);

use Chatom\ChannelTypes\ChannelTypeDefinition;
use Chatom\ChannelTypes\ChannelTypeRegistry;
use Chatom\ChatManager;
use Chatom\Drivers\Broadcast\NullBroadcastDriver;
use Chatom\Panels\PanelRegistry;
use Chatom\Panels\PanelTableResolver;
use Chatom\Presence\CachePresenceStore;
use Chatom\Schema\IdStrategyResolver;

/*
|--------------------------------------------------------------------------
| Singletons — one shared instance per app
|--------------------------------------------------------------------------
| The provider binds ChatManager / ChannelTypeRegistry / IdStrategyResolver /
| PanelRegistry as singletons, so repeated resolution must return the very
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

it('resolves PanelRegistry as a singleton', function (): void {
    expect(app(PanelRegistry::class))->toBe(app(PanelRegistry::class));
});

it('resolves PanelTableResolver from the container', function (): void {
    expect(app(PanelTableResolver::class))->toBeInstanceOf(PanelTableResolver::class);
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
