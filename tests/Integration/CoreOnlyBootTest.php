<?php

declare(strict_types=1);

namespace Chatom\Tests\Integration;

use Chatom\ChatomServiceProvider;
use Chatom\Tests\TestCase;

class CoreOnlyBootTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [ChatomServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        // The base harness exposes every optional endpoint group; the engine alone lists none.
        $app['config']->set('chatom.route.endpoints', []);
        $app['config']->set('chatom.drivers.presence', 'array');
        $app['config']->set('chatom.drivers.search', 'null');
    }

    public function test_engine_boots_without_companion_routes_or_real_drivers(): void
    {
        $uris = collect($this->app->make('router')->getRoutes())
            ->map(static fn ($route): string => $route->uri())
            ->all();

        $this->assertNotContains('api/v1/chatom/channels/{channel}/search', $uris);
        $this->assertNotContains('api/v1/chatom/channels/{channel}/attachments', $uris);
        $this->assertNotContains('api/v1/chatom/presence/heartbeat', $uris);
        $this->assertSame('null', config('chatom.drivers.search'));
        $this->assertSame('null', config('chatom.drivers.storage'));
        $this->assertSame('array', config('chatom.drivers.presence'));
        $this->assertSame('null', config('chatom.drivers.broadcast'));
        $this->assertSame('null', config('chatom.drivers.push'));
        $commands = array_keys($this->app->make('Illuminate\Contracts\Console\Kernel')->all());
        $this->assertContains('chatom:relay', $commands);
        $this->assertNotContains('chatom:webhooks:retry', $commands);
        $this->assertNotContains('chatom:webhooks:redrive', $commands);
    }
}
