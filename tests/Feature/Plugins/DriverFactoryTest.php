<?php

declare(strict_types=1);

use Chatom\ChatManager;
use Chatom\Configuration\Data\DriverSettings;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Notifications\Contracts\PushDriver;
use Chatom\Notifications\Internal\Drivers\NullPushDriver;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Plugins\Internal\PluginGraphCompiler;
use Chatom\Tests\Fixtures\Plugins\Drivers\BuiltinNamePlugin;
use Chatom\Tests\Fixtures\Plugins\Drivers\DriversPlugin;
use Chatom\Tests\Fixtures\Plugins\Drivers\RecordingPushDriver;
use Chatom\Tests\Fixtures\Plugins\Drivers\RivalDriversPlugin;
use Chatom\Tests\Fixtures\Plugins\Drivers\WithDriversPlugin;

uses(WithDriversPlugin::class);

it('uses the plugin default driver while the host keeps the core fallback', function (): void {
    $driver = app(PushDriver::class);

    expect(app(DriverSettings::class)->push)->toBe('recording')
        ->and($driver)->toBeInstanceOf(RecordingPushDriver::class)
        ->and($driver->name)->toBe('recording');
});

it('resolves a graph driver before an extend() closure of the same name', function (): void {
    $manager = app(ChatManager::class);
    $manager->extend('push', 'echo-push', static fn (): PushDriver => new NullPushDriver);

    $driver = $manager->pushDriver('echo-push');

    expect($driver)->toBeInstanceOf(RecordingPushDriver::class)
        ->and($driver->name)->toBe('echo-push');
});

it('refuses a plugin driver named like a core built-in driver', function (): void {
    expect(fn () => (new PluginGraphCompiler)->compile([BuiltinNamePlugin::class]))
        ->toThrow(InvalidPluginGraphException::class, 'PLUGIN_DUPLICATE_CONTRIBUTION driver push:null (core, test.builtin-name)');
});

it('keeps an explicit host driver over the plugin default', function (): void {
    ChatomConfig::set('chatom.drivers.push', 'custom');
    app(ChatManager::class)->extend('push', 'custom', static fn (): PushDriver => new NullPushDriver);

    expect(app(DriverSettings::class)->push)->toBe('custom')
        ->and(app(PushDriver::class))->toBeInstanceOf(NullPushDriver::class);
});

it('names the plugin drivers among the available ones', function (): void {
    expect(fn () => app(ChatManager::class)->pushDriver('missing'))
        ->toThrow(InvalidArgumentException::class, 'Available: null, recording, echo-push');
});

it('refuses two plugins that both claim the default driver of a type', function (): void {
    expect(fn () => (new PluginGraphCompiler)->compile([DriversPlugin::class, RivalDriversPlugin::class]))
        ->toThrow(InvalidPluginGraphException::class, 'PLUGIN_DUPLICATE_CONTRIBUTION driver-default push (test.drivers, test.rival-drivers)');
});
