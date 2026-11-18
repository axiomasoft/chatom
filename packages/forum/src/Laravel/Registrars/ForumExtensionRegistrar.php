<?php

declare(strict_types=1);

namespace Chatom\Forum\Laravel\Registrars;

use Chatom\Forum\Configuration\ForumOptions;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Panels\ForumPanelProvider;
use Chatom\Forum\Schema\ForumSchemaSets;
use Chatom\Plugins\Plugins;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use Packman\Extensions\Laravel\ExtensionFacetRegistrar;
use Packman\Foundation\Concerns\RegistersNothingOnBoot;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Panels\Contracts\Registry\PanelRegistry;
use Packman\Panels\Laravel\PanelsServiceProvider;
use Packman\Plugins\Contracts\Registry\PluginInspector;
use Packman\Plugins\Exceptions\Registry\RegistryFrozenException;
use Packman\Plugins\Laravel\ExtensionRegistrar;
use Packman\Schema\Laravel\SchemaExtensions;

/** Registers Chatom forum Packman extension facets, schema sets, panels, problems, and doctor check. */
#[Internal('Package registrar invoked by ForumServiceProvider.')]
final class ForumExtensionRegistrar implements PackageRegistrar
{
    use RegistersNothingOnBoot;

    public function register(Application $app): void
    {
        $plugin = new ForumPlugin;
        $manifestPath = dirname(__DIR__, 3).'/composer.json';

        if (! $app->bound(PanelRegistry::class) && class_exists(PanelsServiceProvider::class)) {
            $app->register(PanelsServiceProvider::class);
        }

        if (! $app->resolved(PluginInspector::class)) {
            try {
                ExtensionRegistrar::builtIn(ForumPlugin::class);

                if (ExtensionRegistrar::hasPendingPlugins($app)) {
                    (new ExtensionRegistrar)->register($app);
                }
            } catch (RegistryFrozenException) {
                // Re-running register() after Packman sealed its plugin catalog is an idempotent no-op.
            }
        }

        $app->singletonIf(ForumSchemaSets::class, static fn (Application $app): ForumSchemaSets => new ForumSchemaSets(
            connectionResolver: static fn (): ?string => $app->bound(ForumOptions::class) ? $app->make(ForumOptions::class)->connection : null,
        ));
        ExtensionFacetRegistrar::register($app, $plugin, $manifestPath);
        SchemaExtensions::register($app, $plugin, $plugin->manifest()->id);
        $app->bind(ForumPanelProvider::class, static fn (Application $app): ForumPanelProvider => new ForumPanelProvider($app));
        $app->tag([ForumPanelProvider::class], 'packman.panels.providers');
        Plugins::add($app, ForumPlugin::class);
    }
}
