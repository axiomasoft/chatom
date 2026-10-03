<?php

declare(strict_types=1);

namespace Acme\LeakyPlugin;

use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Tests\Fixtures\Plugins\Contracts\CorrectStage;

final class LeakyPlugin implements Plugin
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest('tests.leaky', 'acme/leaky');
    }

    public function register(PluginRegistrar $registrar): void
    {
        // A sibling namespace belongs to another plugin, outside this plugin's root.
        $registrar->stage(StageDefinition::make('tests.leaky-stage')->for('message.send')->in(Phase::Validate)->handledBy(CorrectStage::class));
    }
}
