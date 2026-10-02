<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Fixtures\Plugins;

use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;

/** Positive control: the same registrations with declarations instead of closures analyse clean. */
final class TypedRegistrar implements Plugin
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest('acme.typed', 'acme/typed');
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar->stage(StageDefinition::make('acme.validate')->for('message.send')->in(Phase::Validate));
        $registrar->routes(__DIR__.'/routes.php');
    }
}
