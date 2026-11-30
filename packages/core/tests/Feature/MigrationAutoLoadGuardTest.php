<?php

declare(strict_types=1);

use Chatom\ChatomServiceProvider;
use Illuminate\Foundation\Application;

it('registers zero chatom migration paths when packman.schema.auto_load_migrations is false', function (): void {
    $app = $this->createApplication();
    $app['config']->set('packman.schema.auto_load_migrations', false);

    // Boot a fresh ChatomServiceProvider instance against a fresh migrator to verify S21 guard.
    $fresh = new Application($app->basePath());
    $fresh->instance('env', 'testing');
    $fresh->instance('config', $app['config']);
    $fresh->instance('events', $app['events']);
    $fresh->instance('db', $app['db']);
    $fresh->instance('cache', $app['cache']);
    $fresh->instance('files', $app['files']);
    $fresh->instance('log', $app['log']);

    $migrator = new class
    {
        /** @var list<string> */
        public array $registered = [];

        public function path(string $path): void
        {
            $this->registered[] = $path;
        }
    };
    $fresh->instance('migrator', $migrator);

    $provider = new ChatomServiceProvider($fresh);
    $provider->register();
    $provider->boot();

    $chatomPaths = array_filter(
        $migrator->registered,
        static fn (string $path): bool => str_contains($path, '/chatom/'),
    );

    expect($chatomPaths)->toBe([])
        ->and($app)->toBeInstanceOf(Application::class);

    // Also verify default true behavior registers core migrations.
    $app['config']->set('packman.schema.auto_load_migrations', true);
    $migratorEnabled = new class
    {
        /** @var list<string> */
        public array $registered = [];

        public function path(string $path): void
        {
            $this->registered[] = $path;
        }
    };
    $freshEnabled = new Application($app->basePath());
    $freshEnabled->instance('env', 'testing');
    $freshEnabled->instance('config', $app['config']);
    $freshEnabled->instance('events', $app['events']);
    $freshEnabled->instance('db', $app['db']);
    $freshEnabled->instance('cache', $app['cache']);
    $freshEnabled->instance('files', $app['files']);
    $freshEnabled->instance('log', $app['log']);
    $freshEnabled->instance('migrator', $migratorEnabled);

    $providerEnabled = new ChatomServiceProvider($freshEnabled);
    $providerEnabled->register();
    $providerEnabled->boot();

    $enabledPaths = array_filter(
        $migratorEnabled->registered,
        static fn (string $path): bool => str_contains($path, '/chatom/'),
    );
    expect($enabledPaths)->not->toBeEmpty();
});
