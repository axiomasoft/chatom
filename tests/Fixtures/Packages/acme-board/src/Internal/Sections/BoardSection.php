<?php

declare(strict_types=1);

namespace Acme\Board\Internal\Sections;

use Acme\Board\Internal\Settings\BoardSettings;
use Chatom\Configuration\Contracts\ConfigReader;
use Chatom\Configuration\Contracts\ConfigSection;

final class BoardSection implements ConfigSection
{
    public function key(): string
    {
        return 'acme-board';
    }

    public function settingsClass(): string
    {
        return BoardSettings::class;
    }

    public function compile(ConfigReader $config): BoardSettings
    {
        return new BoardSettings(
            idStrategy: $config->oneOf('id_strategy', 'ulid', ['bigint', 'ulid', 'uuid7'], doc: 'Key strategy of the board space; fixed once the space has been migrated.'),
            threads: $config->bool('threads', false, doc: 'Discuss every topic through the threads package: the space switches the acme_threads capability on and new topics are bound as subjects.'),
        );
    }
}
