<?php

declare(strict_types=1);

use Chatom\ChatManager;
use Chatom\Configuration\Data\DriverSettings;
use Chatom\Configuration\Internal\Services\DefinitionsLoader;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Search\Internal\Drivers\DatabaseSearchDriver;
use Chatom\Search\Internal\SearchPlugin;

it('registers the database driver always, leaves the choice to the host and ships no routes of its own', function (): void {
    expect(app(RuntimeDefinitions::class)->plugins->order)->toContain(SearchPlugin::ID)
        ->and(app(RuntimeDefinitions::class)->plugins->routeGroups)->toBe([])
        ->and(app(RuntimeDefinitions::class)->plugins->driverDefaults)->not->toHaveKey('search')
        ->and(app(DriverSettings::class)->search)->toBe('null');

    ChatomConfig::set('chatom.drivers.search', 'database');

    expect(app(ChatManager::class)->searchDriver())->toBeInstanceOf(DatabaseSearchDriver::class);
});

it('drops the search driver when the plugin is disabled', function (): void {
    $definitions = app(DefinitionsLoader::class)->compileWith(['chatom.plugins.disabled' => [SearchPlugin::ID]]);

    expect($definitions->settings[DriverSettings::class]->search)->toBe('null')
        ->and($definitions->plugins->drivers)->not->toHaveKey('search');
});
