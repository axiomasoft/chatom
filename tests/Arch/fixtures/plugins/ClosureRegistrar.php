<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Fixtures\Plugins;

use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\PluginRegistrar;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;

/** Negative fixture: the registrar accepts class names, scalars and value objects only, never a Closure. */
final class ClosureRegistrar implements ChatomExtension, ExtensionPlugin
{
    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest('acme.closure');
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        $registrar->stage(static fn (): bool => true);
        $registrar->routeGroup(static fn (): bool => true);
    }
}
