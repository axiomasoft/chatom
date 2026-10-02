<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Sections;

use Chatom\Configuration\Contracts\ConfigReader;
use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Configuration\Internal\Settings\ExtraDataSettings;

final class ExtraDataSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom.extra_data';
    }

    public function settingsClass(): string
    {
        return ExtraDataSettings::class;
    }

    public function compile(ConfigReader $config): ExtraDataSettings
    {
        return new ExtraDataSettings($config->bool('enabled', true, doc: 'Create and expose the extra_data column; false omits it from new installs.'));
    }
}
