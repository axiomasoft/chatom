<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Chatom;
use Chatom\Configuration\Data\RouteSettings;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Messages\Data\SendMessage;
use Chatom\Tests\Support\Bootstrap\HostApplication;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Router;

trait WithChatomRoutesDisabled
{
    /** @param Application $app */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('chatom.route.enabled', false);
    }
}

uses(WithChatomRoutesDisabled::class, RefreshDatabase::class);

it('honours the route opt-out before and after rebuilding the route cache', function (): void {
    $host = HostApplication::create(case: 'route-opt-out-'.getmypid(), discovery: false, packages: ['chatom.forum']);
    $files = new Filesystem;
    $files->put($host->base.'/routes/web.php', "<?php\nIlluminate\\Support\\Facades\\Route::get('/host', static fn () => 'host')->name('host');\n");
    // Cached closures have no reflection source path; compare the registered surface.
    $surface = static fn (array $routes): array => array_map(static fn (array $route): array => array_diff_key($route, ['path' => true]), $routes);

    try {
        // Omit the flag first to prove the shipped default, then rebuild both ways.
        foreach ([null, false, true, false] as $enabled) {
            $route = ['endpoints' => ['presence', 'typing', 'search']];

            if ($enabled !== null) {
                $route['enabled'] = $enabled;
            }

            $files->put($host->base.'/config/chatom.php', '<?php return '.var_export([
                'plugins' => ['disabled' => array_values(array_diff(HostApplication::PACKAGE_IDS, ['chatom.forum']))],
                'route' => $route,
            ], true).";\n");
            $host->artisan('route:clear');
            $uncached = json_decode($host->artisan('route:list', '--json'), true, flags: JSON_THROW_ON_ERROR);
            $host->artisan('route:cache');
            $cached = json_decode($host->artisan('route:list', '--json'), true, flags: JSON_THROW_ON_ERROR);

            expect($surface($cached))->toBe($surface($uncached))
                ->and(is_file($host->base.'/bootstrap/cache/routes-v7.php'))->toBeTrue();
            $names = array_column($cached, 'name');
            expect($names)->toContain('host');

            if ($enabled === false) {
                expect(array_values(array_filter($names, static fn (?string $name): bool => str_starts_with($name ?? '', 'chatom.'))))->toBe([]);

                continue;
            }

            expect($names)->toContain(
                'chatom.messages.store',
                'chatom.forum.topics.store',
                'chatom.presence.heartbeat',
                'chatom.typing.start',
                'chatom.channels.search',
            );
        }
    } finally {
        $files->deleteDirectory($host->base);
    }
});

it('keeps domain operations and core and plugin commands available with routes disabled', function (): void {
    expect(app(RouteSettings::class)->enabled)->toBeFalse()
        ->and(array_filter(array_keys(app(Router::class)->getRoutes()->getRoutesByName()), static fn (string $name): bool => str_starts_with($name, 'chatom.')))->toBe([]);

    $api = app(Chatom::class);
    $actor = ActorRef::of(type: 'user', id: '00000000-0000-7000-8000-000000000001');
    $channel = $api->channels()->create(new CreateChannel(type: 'messaging', createdBy: $actor));
    $sent = $api->messages()->send(SendMessage::text(channel: $channel->id, sender: $actor, body: 'Headless message'));

    expect($sent->message->body)->toBe('Headless message');
    $this->assertDatabaseHas('chatom_messages', ['id' => $sent->message->id->value, 'body' => 'Headless message']);
    $commands = app(Kernel::class)->all();
    expect($commands)->toHaveKeys(['chatom:about', 'chatom:forum:rerank']);
    $this->artisan('chatom:about', ['--json' => true])->assertSuccessful();
});

it('rejects a non-boolean route opt-out setting', function (): void {
    ChatomConfig::set('chatom.route.enabled', 'maybe');

    try {
        expect(static fn () => app(RouteSettings::class))
            ->toThrow(InvalidConfigurationException::class, 'chatom.route.enabled: must be a boolean');
    } finally {
        ChatomConfig::set('chatom.route.enabled', false);
    }
});
