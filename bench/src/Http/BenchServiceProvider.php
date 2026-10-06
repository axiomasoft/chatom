<?php

declare(strict_types=1);

namespace Chatom\Bench\Http;

use Chatom\Bench\Console\SeedCommand;
use Illuminate\Support\ServiceProvider;

/**
 * Turns a Laravel host into the bench application. Active when `CHATOM_BENCH=1` (the compose stand) or after
 * {@see self::useDirectDrivers()} (the Docker-free direct runner); inert everywhere else, so loading it by autoload
 * alone changes nothing.
 */
final class BenchServiceProvider extends ServiceProvider
{
    private static bool $direct = false;

    /** Direct mode has neither Valkey nor S3: presence is in-process, storage is off. */
    public static function useDirectDrivers(): void
    {
        self::$direct = true;
    }

    public function register(): void
    {
        if (! self::$direct && getenv('CHATOM_BENCH') !== '1') {
            return;
        }

        $spaces = config('chatom.spaces', []);
        $this->app['config']->set([
            'chatom.spaces' => [...is_array($spaces) ? $spaces : [], BenchSpaceBProvider::class],
            'chatom.actors.providers' => [BenchActorProvider::class],
            'chatom.drivers.broadcast' => 'null',
            'chatom.drivers.storage' => self::$direct ? 'null' : 'flysystem',
            'chatom.drivers.presence' => self::$direct ? 'array' : 'redis',
            'chatom.drivers.search' => 'null',
        ]);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([SeedCommand::class]);
        }
    }
}
