<?php

declare(strict_types=1);

namespace Acme\LeakyPlugin;

use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Tests\Fixtures\Plugins\Contracts\CorrectStage;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;

final class LeakyPlugin implements ChatomExtension, ExtensionPlugin
{
    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest('tests.leaky');
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        // A sibling namespace belongs to another plugin, outside this plugin's root.
        $registrar->stage(StageDefinition::make('tests.leaky-stage')->for('message.send')->in(Phase::Validate)->handledBy(CorrectStage::class));
    }
}
