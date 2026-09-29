<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Sections;

use Chatom\Configuration\Contracts\ConfigReader;
use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Configuration\Data\IdStrategySettings;
use Chatom\Schema\Contracts\IdStrategy;
use Chatom\Schema\Internal\AutoIncrementIds;
use Chatom\Schema\Internal\UlidIds;
use Chatom\Schema\Internal\Uuid7Ids;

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
        $strategies = $config->stringMap('strategies', ['uuid7' => Uuid7Ids::class, 'ulid' => UlidIds::class, 'bigint' => AutoIncrementIds::class]);
        foreach ($strategies as $key => $class) {
            if (! is_a($class, IdStrategy::class, true)) {
                $config->fail("strategies.{$key}", "ids.strategies.{$key} class [{$class}] must implement or extend ".IdStrategy::class.'.');
            }
        }

        return new IdStrategySettings($config->oneOf('default', 'uuid7', array_keys($strategies) ?: ['uuid7']), $strategies);
    }
}
