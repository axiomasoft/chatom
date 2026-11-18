<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage\Laravel\Registrars;

use Chatom\Plugins\Plugins;
use Chatom\VoiceMessage\Panels\VoiceMessagePanelProvider;
use Chatom\VoiceMessage\VoiceMessagePlugin;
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

/** Registers Chatom voice-message Packman extension facets, panels, problems, and doctor check. */
#[Internal('Package registrar invoked by VoiceMessageServiceProvider.')]
final class VoiceMessageExtensionRegistrar implements PackageRegistrar
{
    use RegistersNothingOnBoot;

    public function register(Application $app): void
    {
        $plugin = new VoiceMessagePlugin;
        $manifestPath = dirname(__DIR__, 3).'/composer.json';

        if (! $app->bound(PanelRegistry::class) && class_exists(PanelsServiceProvider::class)) {
            $app->register(PanelsServiceProvider::class);
        }

        if (! $app->resolved(PluginInspector::class)) {
            try {
                ExtensionRegistrar::builtIn(VoiceMessagePlugin::class);

                if (ExtensionRegistrar::hasPendingPlugins($app)) {
                    (new ExtensionRegistrar)->register($app);
                }
            } catch (RegistryFrozenException) {
                // Re-running register() after Packman sealed its plugin catalog is an idempotent no-op.
            }
        }

        ExtensionFacetRegistrar::register($app, $plugin, $manifestPath);
        $app->bind(VoiceMessagePanelProvider::class, static fn (Application $app): VoiceMessagePanelProvider => new VoiceMessagePanelProvider($app));
        $app->tag([VoiceMessagePanelProvider::class], 'packman.panels.providers');
        Plugins::add($app, VoiceMessagePlugin::class);
    }
}
