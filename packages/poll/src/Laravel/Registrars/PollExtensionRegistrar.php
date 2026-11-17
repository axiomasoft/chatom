<?php

declare(strict_types=1);

namespace Chatom\Poll\Laravel\Registrars;

use Chatom\Plugins\Plugins;
use Chatom\Poll\PollPlugin;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use Packman\Extensions\Laravel\ExtensionFacetRegistrar;
use Packman\Foundation\Concerns\RegistersNothingOnBoot;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Plugins\Laravel\ExtensionRegistrar;
use Packman\Schema\Laravel\SchemaExtensions;

/** Registers Chatom poll Packman extension facets, schema sets, problems, and doctor check. */
#[Internal('Package registrar invoked by PollServiceProvider.')]
final class PollExtensionRegistrar implements PackageRegistrar
{
    use RegistersNothingOnBoot;

    public function register(Application $app): void
    {
        $plugin = new PollPlugin;
        $manifestPath = dirname(__DIR__, 3).'/composer.json';

        ExtensionRegistrar::builtIn(PollPlugin::class);

        if (ExtensionRegistrar::hasPendingPlugins($app)) {
            (new ExtensionRegistrar)->register($app);
        }

        ExtensionFacetRegistrar::register($app, $plugin, $manifestPath);
        SchemaExtensions::register($app, $plugin, 'axiomasoft/chatom-poll');
        Plugins::add($app, PollPlugin::class);
    }
}
