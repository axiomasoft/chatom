<?php

declare(strict_types=1);

it('loads every optional endpoint group the host lists, in the core route group', function (): void {
    $routes = app('router')->getRoutes();

    expect($routes->getByName('chatom.presence.heartbeat')->uri())->toBe('api/v1/chatom/presence/heartbeat')
        ->and($routes->getByName('chatom.presence.online')->uri())->toBe('api/v1/chatom/channels/{channel}/online')
        ->and($routes->getByName('chatom.typing.start')->uri())->toBe('api/v1/chatom/channels/{channel}/typing/start')
        ->and($routes->getByName('chatom.typing.stop')->uri())->toBe('api/v1/chatom/channels/{channel}/typing/stop')
        ->and($routes->getByName('chatom.channels.search')->uri())->toBe('api/v1/chatom/channels/{channel}/search')
        ->and($routes->getByName('chatom.typing.start')->gatherMiddleware())->toContain('chatom.user');
});
