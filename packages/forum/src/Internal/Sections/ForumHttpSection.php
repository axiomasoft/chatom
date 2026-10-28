<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Sections;

use Chatom\Configuration\Contracts\ConfigReader;
use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Forum\Internal\Settings\ForumHttpSettings;

final class ForumHttpSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom-forum.http';
    }

    public function settingsClass(): string
    {
        return ForumHttpSettings::class;
    }

    public function compile(ConfigReader $config): ForumHttpSettings
    {
        return new ForumHttpSettings($config->oneOf('profile', 'standard-ui', ['standard-ui', 'headless'], doc: 'standard-ui requires core message/read/reaction endpoints. Explicit headless profile requires host-owned protected post adapters.'));
    }
}
