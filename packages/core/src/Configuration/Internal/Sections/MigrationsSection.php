<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Sections;

use Chatom\Configuration\Contracts\ConfigReader;
use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Configuration\Internal\Settings\MigrationSettings;

final class MigrationsSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom.migrations';
    }

    public function settingsClass(): string
    {
        return MigrationSettings::class;
    }

    public function compile(ConfigReader $config): MigrationSettings
    {
        return new MigrationSettings($config->nullableString('path'));
    }
}
