<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage\Laravel\Registrars;

use Chatom\Plugins\Plugins;
use Chatom\VoiceMessage\VoiceMessagePlugin;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use Packman\Extensions\Laravel\ExtensionFacetRegistrar;
use Packman\Foundation\Concerns\RegistersNothingOnBoot;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Plugins\Laravel\ExtensionRegistrar;

/** Registers Chatom voice-message Packman extension facets, problems, and doctor check. */
#[Internal('Package registrar invoked by VoiceMessageServiceProvider.')]
final class VoiceMessageExtensionRegistrar implements PackageRegistrar
{
    use RegistersNothingOnBoot;

    public function register(Application $app): void
    {
        $plugin = new VoiceMessagePlugin;
        $manifestPath = dirname(__DIR__, 3).'/composer.json';

        ExtensionRegistrar::builtIn(VoiceMessagePlugin::class);

        if (ExtensionRegistrar::hasPendingPlugins($app)) {
            (new ExtensionRegistrar)->register($app);
        }

        ExtensionFacetRegistrar::register($app, $plugin, $manifestPath);
        Plugins::add($app, VoiceMessagePlugin::class);
    }
}
