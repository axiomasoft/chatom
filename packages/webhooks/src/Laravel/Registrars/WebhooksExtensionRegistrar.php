<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Laravel\Registrars;

use Chatom\Plugins\Plugins;
use Chatom\Webhooks\WebhooksPlugin;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use Packman\Extensions\Laravel\ExtensionFacetRegistrar;
use Packman\Foundation\Concerns\RegistersNothingOnBoot;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Plugins\Laravel\ExtensionRegistrar;
use Packman\Schema\Laravel\SchemaExtensions;

/** Registers Chatom webhooks Packman extension facets, schema sets, problems, and doctor check. */
#[Internal('Package registrar invoked by WebhooksServiceProvider.')]
final class WebhooksExtensionRegistrar implements PackageRegistrar
{
    use RegistersNothingOnBoot;

    public function register(Application $app): void
    {
        $plugin = new WebhooksPlugin;
        $manifestPath = dirname(__DIR__, 3).'/composer.json';

        ExtensionRegistrar::builtIn(WebhooksPlugin::class);

        if (ExtensionRegistrar::hasPendingPlugins($app)) {
            (new ExtensionRegistrar)->register($app);
        }

        ExtensionFacetRegistrar::register($app, $plugin, $manifestPath);
        SchemaExtensions::register($app, $plugin, 'axiomasoft/chatom-webhooks');
        Plugins::add($app, WebhooksPlugin::class);
    }
}
