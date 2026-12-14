<?php

declare(strict_types=1);

use Chatom\ChatManager;
use Chatom\Configuration\Data\DriverSettings;
use Chatom\Configuration\Internal\Services\DefinitionsLoader;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Presence\Internal\Drivers\CachePresenceStore;
use Chatom\Presence\Internal\PresencePlugin;

it('registers its drivers always, leaves the choice to the host and ships no routes of its own', function (): void {
    expect(app(RuntimeDefinitions::class)->plugins->order)->toContain(PresencePlugin::ID)
        ->and(app(RuntimeDefinitions::class)->plugins->routeGroups)->toBe([])
        ->and(app(RuntimeDefinitions::class)->plugins->driverDefaults)->not->toHaveKey('presence')
        ->and(app(DriverSettings::class)->presence)->toBe('array');

    ChatomConfig::set('chatom.drivers.presence', 'cache');

    expect(app(ChatManager::class)->presenceStore())->toBeInstanceOf(CachePresenceStore::class);
});

it('keeps an explicit host presence driver', function (): void {
    ChatomConfig::set('chatom.drivers.presence', 'redis');

    expect(app(DriverSettings::class)->presence)->toBe('redis');
});

it('drops the presence drivers when the presence plugin is disabled', function (): void {
    $definitions = app(DefinitionsLoader::class)->compileWith(['chatom.plugins.disabled' => [PresencePlugin::ID]]);

    expect($definitions->settings[DriverSettings::class]->presence)->toBe('array')
        ->and($definitions->plugins->drivers)->not->toHaveKey('presence');
});
