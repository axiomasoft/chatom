<?php

declare(strict_types=1);

namespace Chatom\Laravel\Registrars;

use Chatom\Broadcasting\Internal\BroadcastingPlugin;
use Chatom\Diagnostics\ChatomDoctorCheck;
use Chatom\Plugins\ChatomCorePlugin;
use Chatom\Plugins\Plugins;
use Chatom\Presence\Internal\PresencePlugin;
use Chatom\Search\Internal\SearchPlugin;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use Packman\Doctor\Laravel\DoctorChecks;
use Packman\Extensions\Laravel\ExtensionFacetRegistrar;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Plugins\Laravel\ExtensionRegistrar;
use Packman\Schema\Laravel\SchemaExtensions;

/** Registers Chatom's Packman extension descriptor, code plugins, schema sets, problems, and doctor check. */
#[Internal('Package registrar invoked by ChatomServiceProvider.')]
final class ChatomExtensionRegistrar implements PackageRegistrar
{
    public function register(Application $app): void
    {
        $corePlugin = new ChatomCorePlugin;
        $manifestPath = dirname(__DIR__, 3).'/composer.json';

        ExtensionRegistrar::builtIn(
            ChatomCorePlugin::class,
            BroadcastingPlugin::class,
            PresencePlugin::class,
            SearchPlugin::class,
        );
        if (ExtensionRegistrar::hasPendingPlugins($app)) {
            (new ExtensionRegistrar)->register($app);
        }

        ExtensionFacetRegistrar::register($app, $corePlugin, $manifestPath);
        SchemaExtensions::register($app, $corePlugin, 'axiomasoft/chatom');
        DoctorChecks::register($app, ChatomDoctorCheck::class);

        // Core adapters: class-strings only, no I/O. The host picks a driver by name (`chatom.drivers.*`).
        Plugins::add($app, BroadcastingPlugin::class, PresencePlugin::class, SearchPlugin::class);
    }

    public function boot(Application $app): void {}
}
