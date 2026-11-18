<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Laravel\Registrars;

use Chatom\Plugins\Plugins;
use Chatom\Webhooks\Panels\WebhooksPanelProvider;
use Chatom\Webhooks\WebhooksPlugin;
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

/** Registers Chatom webhooks Packman extension facets, schema sets, panels, problems, and doctor check. */
#[Internal('Package registrar invoked by WebhooksServiceProvider.')]
final class WebhooksExtensionRegistrar implements PackageRegistrar
{
    use RegistersNothingOnBoot;

    public function register(Application $app): void
    {
        $plugin = new WebhooksPlugin;
        $manifestPath = dirname(__DIR__, 3).'/composer.json';

        if (! $app->bound(PanelRegistry::class) && class_exists(PanelsServiceProvider::class)) {
            $app->register(PanelsServiceProvider::class);
        }

        if (! $app->resolved(PluginInspector::class)) {
            try {
                ExtensionRegistrar::builtIn(WebhooksPlugin::class);

                if (ExtensionRegistrar::hasPendingPlugins($app)) {
                    (new ExtensionRegistrar)->register($app);
                }
            } catch (RegistryFrozenException) {
                // Re-running register() after Packman sealed its plugin catalog is an idempotent no-op.
            }
        }

        ExtensionFacetRegistrar::register($app, $plugin, $manifestPath);
        SchemaExtensions::register($app, $plugin, $plugin->manifest()->id);
        $app->bind(WebhooksPanelProvider::class, static fn (Application $app): WebhooksPanelProvider => new WebhooksPanelProvider($app));
        $app->tag([WebhooksPanelProvider::class], 'packman.panels.providers');
        Plugins::add($app, WebhooksPlugin::class);
    }
}
