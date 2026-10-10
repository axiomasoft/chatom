<?php

declare(strict_types=1);

namespace Chatom\Bench\Http;

use Chatom\Bench\Console\BaselineCommand;
use Chatom\Bench\Console\DirectCommand;
use Chatom\Bench\Console\ExplainCommand;
use Chatom\Bench\Console\ProbeCommand;
use Chatom\Bench\Console\SeedCommand;
use Chatom\Bench\Console\SnapshotCommand;
use Chatom\Bench\Console\SummarizeCommand;
use Illuminate\Contracts\Config\Repository;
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
        $this->app->make(Repository::class)->set([
            // The Docker-free direct mode keeps one space: the second one would need migration files on disk.
            'chatom.spaces' => self::$direct ? (is_array($spaces) ? $spaces : []) : [...(is_array($spaces) ? $spaces : []), BenchSpaceBProvider::class],
            'chatom.actors.providers' => [BenchActorProvider::class],
            'chatom.drivers.broadcast' => 'null',
            'chatom.drivers.storage' => self::$direct ? 'null' : 'flysystem',
            // `cache` rides the Valkey cache store: the `redis` presence driver fails under phpredis (Redis::set() argument count).
            'chatom.drivers.presence' => self::$direct ? 'array' : 'cache',
            'chatom.drivers.search' => 'null',
        ]);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([SeedCommand::class, DirectCommand::class, SnapshotCommand::class, SummarizeCommand::class, BaselineCommand::class, ExplainCommand::class, ProbeCommand::class]);
        }
    }
}
