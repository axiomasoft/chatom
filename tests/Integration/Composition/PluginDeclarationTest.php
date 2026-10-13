<?php

declare(strict_types=1);

use Acme\A\APlugin;
use Chatom\Capabilities\Data\CapabilityDefinition;
use Chatom\ChatManager;
use Chatom\Events\Enums\EventAudience;
use Chatom\Events\Enums\EventKind;
use Chatom\Events\EventFamily;
use Chatom\Notifications\Contracts\PushDriver;
use Chatom\Plugins\Exceptions\InvalidPluginException;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Plugins\Internal\PluginGraphCompiler;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Realtime\Internal\Drivers\NullBroadcastDriver;
use Chatom\Storage\Exceptions\StorageDriverUnavailableException;
use Chatom\Testkit\DriverTesting;
use Chatom\Tests\Fixtures\Plugins\Drivers\DriversPlugin;
use Chatom\Tests\Fixtures\Plugins\Drivers\DuplicateDriverPlugin;
use Chatom\Tests\Fixtures\Plugins\Drivers\WithDriversPlugin;
use Chatom\Tests\Unit\Plugins\Support\FixturePlugin;
use Illuminate\Filesystem\Filesystem;

require_once __DIR__.'/../../Unit/Plugins/Support/plugins.php';

uses(WithDriversPlugin::class);

/**
 * F13/F02/F03/F15: a plugin names its resources by directory, never by Composer package or sibling id; a driver is
 * a (kind, name) pair with one owner; a core capability id is not a plugin's to define.
 */
beforeEach(function (): void {
    FixturePlugin::reset();
});

it('finds the contracts of a plugin outside any packages directory through its resource root', function (): void {
    $directory = sys_get_temp_dir().'/chatom-resource-root-'.bin2hex(random_bytes(8));
    mkdir($directory.'/resources/contracts/events', 0777, true);
    file_put_contents($directory.'/resources/contracts/events/acme.a.created.json', '{}');

    try {
        $family = new EventFamily('acme.a.created', 'acme.a.created', EventKind::DomainFact, EventAudience::Shared, true, 'acme.a.created', 'message', 'snapshot', owner: 'acme.a');
        $plugin = APlugin::define(new PluginManifest('acme.a', resourceRoot: $directory.'/resources'), static fn (PluginRegistrar $registrar) => $registrar->eventFamily($family));

        $graph = (new PluginGraphCompiler)->compile([$plugin], [], 'fixture');

        expect($graph->resourceRoot('acme.a'))->toBe($directory.'/resources')
            ->and($graph->eventFamilies)->toBe([$family]);
    } finally {
        (new Filesystem)->deleteDirectory($directory);
    }
});

it('refuses a resource root that is relative or climbs with ..', function (string $root): void {
    expect(fn () => new PluginManifest('acme.a', resourceRoot: $root))
        ->toThrow(InvalidPluginException::class, 'PLUGIN_INVALID_RESOURCE_ROOT');
})->with(['/srv/app/../../etc', 'resources', '..\\resources', 'C:\\app\\..\\x']);

it('refuses the same driver kind and name from two plugins', function (): void {
    expect(fn () => (new PluginGraphCompiler)->compile([DriversPlugin::class, DuplicateDriverPlugin::class]))
        ->toThrow(InvalidPluginGraphException::class, 'PLUGIN_DUPLICATE_CONTRIBUTION driver push:recording (test.drivers, test.duplicate-driver)');
});

it('fails resolution with a storage-family error when a factory returns the port of another kind', function (): void {
    DriverTesting::register(app(), 'push', 'wrong-port', static fn (): NullBroadcastDriver => new NullBroadcastDriver);

    expect(fn () => app(ChatManager::class)->pushDriver('wrong-port'))
        ->toThrow(StorageDriverUnavailableException::class, 'does not implement '.PushDriver::class);
});

it('refuses a plugin capability that defines the id of a core Capability case', function (string $id): void {
    $plugin = APlugin::define(new PluginManifest('acme.a'), static fn (PluginRegistrar $registrar) => $registrar->capability(new CapabilityDefinition($id)));

    expect(fn () => (new PluginGraphCompiler)->compile([$plugin], [], 'fixture'))
        ->toThrow(InvalidPluginGraphException::class, "PLUGIN_DUPLICATE_CONTRIBUTION capability {$id} (core, acme.a)");
})->with(['reactions', 'pins', 'extension_child_storage']);
