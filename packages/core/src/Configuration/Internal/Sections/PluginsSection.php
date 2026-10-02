<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Sections;

use Chatom\Configuration\Contracts\ConfigReader;
use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Configuration\Internal\Settings\PluginSettings;
use Chatom\Plugins\PluginManifest;

final class PluginsSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom.plugins';
    }

    public function settingsClass(): string
    {
        return PluginSettings::class;
    }

    public function compile(ConfigReader $config): PluginSettings
    {
        $disabled = $config->stringList('disabled', [], doc: 'Plugin ids to leave out of the plugin graph, e.g. ["chatom.poll"]; an unknown id fails the compile.');

        foreach ($disabled as $id) {
            if (preg_match(PluginManifest::ID_PATTERN, $id) !== 1) {
                $config->fail('disabled', "plugins.disabled [{$id}] is not a plugin id.");
            }
        }

        return new PluginSettings($disabled);
    }
}
