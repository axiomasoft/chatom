<?php

declare(strict_types=1);

namespace Chatom\Forum\Laravel\Registrars;

use Chatom\Forum\ForumPlugin;
use Chatom\Plugins\Plugins;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use Packman\Extensions\Laravel\ExtensionFacetRegistrar;
use Packman\Foundation\Concerns\RegistersNothingOnBoot;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Plugins\Laravel\ExtensionRegistrar;
use Packman\Schema\Laravel\SchemaExtensions;

/** Registers Chatom forum Packman extension facets, schema ownership, problems, and doctor check. */
#[Internal('Package registrar invoked by ForumServiceProvider.')]
final class ForumExtensionRegistrar implements PackageRegistrar
{
    use RegistersNothingOnBoot;

    public function register(Application $app): void
    {
        $plugin = new ForumPlugin;
        $manifestPath = dirname(__DIR__, 3).'/composer.json';

        ExtensionRegistrar::builtIn(ForumPlugin::class);

        if (ExtensionRegistrar::hasPendingPlugins($app)) {
            (new ExtensionRegistrar)->register($app);
        }

        ExtensionFacetRegistrar::register($app, $plugin, $manifestPath);
        SchemaExtensions::register($app, $plugin, 'axiomasoft/chatom-forum');
        Plugins::add($app, ForumPlugin::class);
    }
}
