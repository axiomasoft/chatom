<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Sections;

use Chatom\Configuration\Contracts\ConfigReader;
use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Configuration\Data\RouteSettings;
use Chatom\Http\Enums\EndpointGroup;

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
        return new RouteSettings(
            $config->string('prefix', 'api/v1/chatom', pattern: '#^[A-Za-z0-9/_.-]+$#', doc: 'URL prefix for every chatom route.'),
            $config->stringList('middleware', ['api'], doc: 'Middleware applied to every chatom route before chatom.user.'),
            array_map(
                EndpointGroup::from(...),
                array_values(array_unique($config->stringList('endpoints', [], array_column(EndpointGroup::cases(), 'value'), doc: 'Optional HTTP endpoint groups to expose: presence, typing, search. Their routes load only when listed. Rebuild route:cache after a change.'))),
            ),
        );
    }
}
