<?php

declare(strict_types=1);

use Chatom\ChatManager;
use Chatom\Configuration\Data\DriverSettings;
use Chatom\Configuration\Internal\Services\DefinitionsLoader;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Search\Internal\Drivers\DatabaseSearchDriver;
use Chatom\Search\SearchPlugin;

it('selects database search and keeps its route in one core group', function (): void {
    expect(app(RuntimeDefinitions::class)->plugins->order)->toContain(SearchPlugin::ID)
        ->and(app(DriverSettings::class)->search)->toBe('database')
        ->and(app(ChatManager::class)->searchDriver())->toBeInstanceOf(DatabaseSearchDriver::class)
        ->and(app('router')->getRoutes()->getByName('chatom.channels.search')->uri())->toBe('api/v1/chatom/channels/{channel}/search');
});

it('restores core search and drops the route when the plugin is disabled', function (): void {
    $definitions = app(DefinitionsLoader::class)->compileWith(['chatom.plugins.disabled' => [SearchPlugin::ID]]);

    expect($definitions->settings[DriverSettings::class]->search)->toBe('null')
        ->and($definitions->plugins->drivers)->not->toHaveKey('search')
        ->and($definitions->plugins->routes)->toBe([]);
});
