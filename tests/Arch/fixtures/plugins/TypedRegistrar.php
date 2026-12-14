<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Fixtures\Plugins;

use Chatom\Http\RouteContribution;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\PluginRegistrar;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;

/** Positive control: the same registrations with declarations instead of closures analyse clean. */
final class TypedRegistrar implements ChatomExtension, ExtensionPlugin
{
    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest('acme.typed');
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        $registrar->stage(StageDefinition::make('acme.validate')->for('message.send')->in(Phase::Validate));
        $registrar->routeGroup(new RouteContribution('acme.routes', __DIR__.'/routes.php'));
    }
}
