<?php

declare(strict_types=1);

use Chatom\Core\Tests\Support\TypingOnlyEndpointsTestCase;

uses(TypingOnlyEndpointsTestCase::class);

it('loads only the listed group', function (): void {
    $routes = app('router')->getRoutes();

    expect($routes->getByName('chatom.typing.start'))->not->toBeNull()
        ->and($routes->getByName('chatom.typing.stop'))->not->toBeNull()
        ->and($routes->getByName('chatom.presence.heartbeat'))->toBeNull()
        ->and($routes->getByName('chatom.presence.online'))->toBeNull()
        ->and($routes->getByName('chatom.channels.search'))->toBeNull();
});
