<?php

declare(strict_types=1);

namespace Chatom\Attachments\Laravel\Registrars;

use Chatom\Attachments\AttachmentsPlugin;
use Chatom\Plugins\Plugins;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use Packman\Extensions\Laravel\ExtensionFacetRegistrar;
use Packman\Foundation\Concerns\RegistersNothingOnBoot;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Plugins\Laravel\ExtensionRegistrar;
use Packman\Schema\Laravel\SchemaExtensions;

/** Registers Chatom attachments Packman extension facets, schema sets, problems, and doctor check. */
#[Internal('Package registrar invoked by AttachmentsServiceProvider.')]
final class AttachmentsExtensionRegistrar implements PackageRegistrar
{
    use RegistersNothingOnBoot;

    public function register(Application $app): void
    {
        $plugin = new AttachmentsPlugin;
        $manifestPath = dirname(__DIR__, 3).'/composer.json';

        ExtensionRegistrar::builtIn(AttachmentsPlugin::class);

        if (ExtensionRegistrar::hasPendingPlugins($app)) {
            (new ExtensionRegistrar)->register($app);
        }

        ExtensionFacetRegistrar::register($app, $plugin, $manifestPath);
        SchemaExtensions::register($app, $plugin, 'axiomasoft/chatom-attachments');
        Plugins::add($app, AttachmentsPlugin::class);
    }
}
