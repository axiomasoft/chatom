<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Sections;

use Chatom\Configuration\Contracts\ConfigReader;
use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Configuration\Data\RouteSettings;

final class RouteSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom.route';
    }

    public function settingsClass(): string
    {
        return RouteSettings::class;
    }

    public function compile(ConfigReader $config): RouteSettings
    {
        return new RouteSettings($config->string('prefix', 'api/v1/chatom', pattern: '#^[A-Za-z0-9/_.-]+$#', doc: 'URL prefix for every chatom route.'), $config->stringList('middleware', ['api'], doc: 'Middleware applied to every chatom route before chatom.user.'));
    }
}
