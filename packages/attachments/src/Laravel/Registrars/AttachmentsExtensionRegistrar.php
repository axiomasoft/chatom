<?php

declare(strict_types=1);

namespace Chatom\Attachments\Laravel\Registrars;

use Chatom\Attachments\AttachmentsPlugin;
use Chatom\Attachments\Panels\AttachmentsPanelProvider;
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

/** Registers Chatom attachments Packman extension facets, schema sets, panels, problems, and doctor check. */
#[Internal('Package registrar invoked by AttachmentsServiceProvider.')]
final class AttachmentsExtensionRegistrar implements PackageRegistrar
{
    use RegistersNothingOnBoot;

    public function register(Application $app): void
    {
        $plugin = new AttachmentsPlugin;
        $manifestPath = dirname(__DIR__, 3).'/composer.json';

        if (! $app->bound(PanelRegistry::class) && class_exists(PanelsServiceProvider::class)) {
            $app->register(PanelsServiceProvider::class);
        }

        if (! $app->resolved(PluginInspector::class)) {
            try {
                ExtensionRegistrar::builtIn(AttachmentsPlugin::class);

                if (ExtensionRegistrar::hasPendingPlugins($app)) {
                    (new ExtensionRegistrar)->register($app);
                }
            } catch (RegistryFrozenException) {
                // Re-running register() after Packman sealed its plugin catalog is an idempotent no-op.
            }
        }

        ExtensionFacetRegistrar::register($app, $plugin, $manifestPath);
        SchemaExtensions::register($app, $plugin, $plugin->manifest()->id);
        $app->bind(AttachmentsPanelProvider::class, static fn (Application $app): AttachmentsPanelProvider => new AttachmentsPanelProvider($app));
        $app->tag([AttachmentsPanelProvider::class], 'packman.panels.providers');
        Plugins::add($app, AttachmentsPlugin::class);
    }
}
