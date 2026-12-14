<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Composition;

use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\Data\MessageContributorDefinition;
use Chatom\Plugins\PluginRegistrar;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;

/** Registers a message contributor that counts its hydrate() calls. */
final class CountingContributorPlugin implements ChatomExtension, ExtensionPlugin
{
    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest(id: 'acme.counting');
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        $registrar->messageContributorDefinition(new MessageContributorDefinition('counting', CountingContributor::class, ['badge']));
    }
}
