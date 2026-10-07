<?php

declare(strict_types=1);

namespace Chatom\Bench\Direct;

use Chatom\Bench\Guard\DisposableDatabase;
use Chatom\Bench\Http\BenchServiceProvider;
use Illuminate\Foundation\Application;
use Orchestra\Testbench\Foundation\Application as Testbench;
use Symfony\Component\Yaml\Yaml;

/**
 * Boots the packages in a Testbench application so the direct profiles run without Docker (`bench/bin/direct.php`):
 * the providers of `testbench.yaml`, the bench provider in direct mode (in-process presence, no storage, one space) and
 * the database of the `DB_*` environment, which must pass the disposable-database guard.
 */
final class DirectApplication
{
    public static function create(): Application
    {
        BenchServiceProvider::useDirectDrivers();
        $root = dirname(__DIR__, 3);
        /** @var array{providers: list<string>} $config */
        $config = Yaml::parseFile($root.'/testbench.yaml');

        return Testbench::create(
            resolvingCallback: static function (Application $app): void {
                $connection = self::connection();
                DisposableDatabase::assertSafe($connection);
                // Testbench resolves this callback before configuration exists; configure before providers boot.
                $app->booting(static function (Application $app) use ($connection): void {
                    $app['config']->set('database.default', 'bench');
                    $app['config']->set('database.connections.bench', $connection);
                    $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('b', 32)));
                });
            },
            options: ['extra' => ['providers' => [...array_map(static fn (string $provider): string => str_replace('\\\\', '\\', $provider), $config['providers']), BenchServiceProvider::class]]],
        );
    }

    /** @return array<string, mixed> */
    public static function connection(): array
    {
        $driver = getenv('DB_CONNECTION') ?: 'sqlite';

        if ($driver === 'sqlite') {
            return ['driver' => 'sqlite', 'database' => getenv('DB_DATABASE') ?: ':memory:', 'prefix' => '', 'foreign_key_constraints' => true];
        }

        return [
            'driver' => $driver,
            'host' => getenv('DB_HOST') ?: '127.0.0.1',
            'port' => getenv('DB_PORT') ?: ($driver === 'pgsql' ? '5432' : '3306'),
            'database' => getenv('DB_DATABASE') ?: 'chatom_bench',
            'username' => getenv('DB_USERNAME') ?: 'bench',
            'password' => getenv('DB_PASSWORD') ?: 'bench',
            'charset' => $driver === 'pgsql' ? 'utf8' : 'utf8mb4',
            'prefix' => '',
            'schema' => 'public',
        ];
    }
}
