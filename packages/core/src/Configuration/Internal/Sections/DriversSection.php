<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Sections;

use Chatom\Configuration\Contracts\ConfigReader;
use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Configuration\Data\DriverSettings;

final class DriversSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom.drivers';
    }

    public function settingsClass(): string
    {
        return DriverSettings::class;
    }

    public function compile(ConfigReader $config): DriverSettings
    {
        return new DriverSettings($config->string('broadcast', 'null', pattern: '/^[a-z][a-z0-9_-]*$/'), $config->string('storage', 'null', pattern: '/^[a-z][a-z0-9_-]*$/'), $config->string('push', 'null', pattern: '/^[a-z][a-z0-9_-]*$/'), $config->string('search', 'null', pattern: '/^[a-z][a-z0-9_-]*$/'), $config->string('presence', 'array', pattern: '/^[a-z][a-z0-9_-]*$/'));
    }
}
