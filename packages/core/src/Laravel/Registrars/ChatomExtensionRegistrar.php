<?php

declare(strict_types=1);

namespace Chatom\Laravel\Registrars;

use Chatom\Broadcasting\Internal\BroadcastingPlugin;
use Chatom\Diagnostics\ChatomDoctorCheck;
use Chatom\Panels\ChatomPanelProvider;
use Chatom\Plugins\ChatomCorePlugin;
use Chatom\Plugins\Plugins;
use Chatom\Presence\Internal\PresencePlugin;
use Chatom\Schema\ChatomSchemaSets;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Data\SchemaPaths;
use Chatom\Search\Internal\SearchPlugin;
use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use Packman\Doctor\Laravel\DoctorChecks;
use Packman\Extensions\Laravel\ExtensionFacetRegistrar;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Plugins\Contracts\Registry\PluginInspector;
use Packman\Plugins\Exceptions\Registry\RegistryFrozenException;
use Packman\Plugins\Laravel\ExtensionRegistrar;
use Packman\Schema\Laravel\SchemaExtensions;

/** Registers Chatom's Packman extension descriptor, code plugins, schema sets, panels, problems, and doctor check. */
#[Internal('Package registrar invoked by ChatomServiceProvider.')]
final class ChatomExtensionRegistrar implements PackageRegistrar
{
    public function register(Application $app): void
    {
        $corePlugin = new ChatomCorePlugin;
        $manifestPath = dirname(__DIR__, 3).'/composer.json';

        if (! $app->resolved(PluginInspector::class)) {
            $previous = Container::getInstance();
            Container::setInstance($app);

            try {
                ExtensionRegistrar::builtIn(
                    ChatomCorePlugin::class,
                    BroadcastingPlugin::class,
                    PresencePlugin::class,
                    SearchPlugin::class,
                );

                if (ExtensionRegistrar::hasPendingPlugins($app)) {
                    (new ExtensionRegistrar)->register($app);
                }
            } catch (RegistryFrozenException) {
                // Re-running register() after Packman sealed its plugin catalog is an idempotent no-op.
            } finally {
                Container::setInstance($previous);
            }
        }

        $app->singletonIf(ChatomSchemaSets::class, static fn (Application $app): ChatomSchemaSets => new ChatomSchemaSets(
            spaceMigrationsResolver: static fn (): ?string => $app->bound(SchemaPaths::class) ? $app->make(SchemaPaths::class)->spaceMigrations : null,
            compiledSchemaResolver: static fn (): ?CompiledSchema => $app->bound(CompiledSchema::class) ? $app->make(CompiledSchema::class) : null,
        ));
        ExtensionFacetRegistrar::register($app, $corePlugin, $manifestPath);
        SchemaExtensions::register($app, $corePlugin, $corePlugin->manifest()->id);
        DoctorChecks::register($app, ChatomDoctorCheck::class);

        $app->bind(ChatomPanelProvider::class, static fn (Application $app): ChatomPanelProvider => new ChatomPanelProvider($app));
        $app->tag([ChatomPanelProvider::class], 'packman.panels.providers');

        // Core adapters: class-strings only, no I/O. The host picks a driver by name (`chatom.drivers.*`).
        Plugins::add($app, BroadcastingPlugin::class, PresencePlugin::class, SearchPlugin::class);
    }

    public function boot(Application $app): void {}
}
