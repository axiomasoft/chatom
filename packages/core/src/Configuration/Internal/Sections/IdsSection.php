<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Sections;

use Chatom\Configuration\Contracts\ConfigReader;
use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Configuration\Data\IdStrategySettings;
use Chatom\Schema\Enums\IdStrategy;

final class IdsSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom.ids';
    }

    public function settingsClass(): string
    {
        return IdStrategySettings::class;
    }

    public function compile(ConfigReader $config): IdStrategySettings
    {
        return new IdStrategySettings(IdStrategy::from($config->oneOf('default', 'uuid7', ['uuid7', 'ulid', 'bigint'], doc: 'Primary key strategy of the default space; recorded at first migration.')));
    }
}
