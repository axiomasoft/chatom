<?php

declare(strict_types=1);

use Chatom\Configuration\Data\RouteSettings;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Http\Internal\Bootstrap\HttpBootstrap;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;

it('registers presence and typing under a custom core prefix with actor authentication', function (): void {
    expect(app(RouteSettings::class)->prefix)->toBe('api/v1/chatom');
    ChatomConfig::override(values: [
        'chatom.route.prefix' => 'custom/chat-api',
        'chatom.route.endpoints' => ['presence', 'typing'],
    ]);
    $router = app(Router::class);
    $previous = $router->getRoutes();

    try {
        $router->setRoutes(new RouteCollection);
        // Exercise the real owning registrar after compiling a host's custom configuration.
        HttpBootstrap::boot(app(), dirname(__DIR__, 6).'/packages/core/routes', static function (string $path): void {
            require $path;
        });
        $router->getRoutes()->refreshNameLookups();

        foreach (['presence.heartbeat', 'presence.online', 'typing.start', 'typing.stop'] as $name) {
            $route = $router->getRoutes()->getByName('chatom.'.$name);
            expect($route)->not->toBeNull()
                ->and($route->uri())->toStartWith('custom/chat-api/')
                ->and($route->gatherMiddleware())->toContain('chatom.user');
        }

        $this->postJson('/custom/chat-api/presence/heartbeat')
            ->assertStatus(401)->assertJsonPath('code', 'unauthenticated');
        $this->getJson('/custom/chat-api/channels/123/online')
            ->assertStatus(401)->assertJsonPath('code', 'unauthenticated');
    } finally {
        $router->setRoutes($previous);
    }
});
