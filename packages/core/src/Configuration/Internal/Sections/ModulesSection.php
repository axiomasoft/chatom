<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Sections;

use Chatom\Configuration\Contracts\ConfigReader;
use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Configuration\Internal\Settings\ModuleSettings;
use Chatom\Plugins\PluginManifest;

final class ModulesSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom';
    }

    public function settingsClass(): string
    {
        return ModuleSettings::class;
    }

    public function compile(ConfigReader $config): ModuleSettings
    {
        $modules = $config->stringList('modules', [], doc: 'Plugin ids of the distribution modules the host runs. A module that is not listed registers nothing; an id no installed module offers fails the compile (MODULE_UNKNOWN). Rebuild config:cache and route:cache after a change.');

        foreach ($modules as $id) {
            if (preg_match(PluginManifest::ID_PATTERN, $id) !== 1) {
                $config->fail('modules', "modules [{$id}] is not a plugin id.");
            }
        }

        return new ModuleSettings(array_values(array_unique($modules)));
    }
}
