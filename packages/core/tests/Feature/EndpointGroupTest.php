<?php

declare(strict_types=1);

use Chatom\Configuration\Data\RouteSettings;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Internal\Services\DefinitionsLoader;
use Chatom\Http\Enums\EndpointGroup;

it('exposes no optional endpoint by default', function (): void {
    expect(app(RouteSettings::class)->endpoints)->toBe([])
        ->and(config('chatom.route.endpoints'))->toBe([]);

    foreach (['chatom.presence.heartbeat', 'chatom.presence.online', 'chatom.typing.start', 'chatom.typing.stop', 'chatom.channels.search'] as $name) {
        expect(app('router')->getRoutes()->getByName($name))->toBeNull();
    }
});

it('compiles the listed groups to the enum, once each', function (): void {
    $settings = app(DefinitionsLoader::class)->compileWith(['chatom.route.endpoints' => ['search', 'presence', 'search']])->settings[RouteSettings::class];

    expect($settings->endpoints)->toBe([EndpointGroup::Search, EndpointGroup::Presence]);
});

it('rejects an unknown endpoint group at compile time', function (): void {
    expect(fn () => app(DefinitionsLoader::class)->compileWith(['chatom.route.endpoints' => ['presence', 'bogus']]))
        ->toThrow(InvalidConfigurationException::class, 'chatom.route.endpoints');
});
