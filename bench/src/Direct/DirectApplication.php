<?php

declare(strict_types=1);

namespace Chatom\Bench\Direct;

use Chatom\Attachments\AttachmentsServiceProvider;
use Chatom\Bench\Guard\DisposableDatabase;
use Chatom\Bench\Http\BenchServiceProvider;
use Chatom\Bench\Results\Values;
use Chatom\Forum\ForumServiceProvider;
use Chatom\Poll\PollServiceProvider;
use Chatom\VoiceMessage\VoiceMessageServiceProvider;
use Chatom\Webhooks\WebhooksServiceProvider;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Foundation\Application;
use Orchestra\Testbench\Foundation\Application as Testbench;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * Boots the packages in a Testbench application so the direct profiles run without Docker (`bench/bin/direct.php`):
 * the providers of `testbench.yaml`, the companion package providers, the bench provider in direct mode (in-process
 * presence, no storage, one space) and the database of the `DB_*` environment, which must pass the disposable-database guard.
 */
final class DirectApplication
{
    /** @var list<class-string> */
    private const array COMPANION_PROVIDERS = [
        AttachmentsServiceProvider::class,
        ForumServiceProvider::class,
        PollServiceProvider::class,
        VoiceMessageServiceProvider::class,
        WebhooksServiceProvider::class,
    ];

    public static function create(): Application
    {
        BenchServiceProvider::useDirectDrivers();
        $root = dirname(__DIR__, 3);
        /** @var array{providers: list<string>} $config */
        $config = Yaml::parseFile($root.'/testbench.yaml');
        $providers = array_values(array_unique([
            ...array_map(static fn (string $provider): string => str_replace('\\\\', '\\', $provider), $config['providers']),
            ...self::COMPANION_PROVIDERS,
            BenchServiceProvider::class,
        ]));

        foreach ($providers as $provider) {
            if (! class_exists($provider)) {
                throw new RuntimeException('Missing bench provider '.$provider);
            }
        }

        return Testbench::create(
            resolvingCallback: static function (Application $app): void {
                $connection = self::connection();
                DisposableDatabase::assertSafe($connection);
                // Testbench resolves this callback before configuration exists; configure before providers boot.
                $app->booting(static function (Application $app) use ($connection): void {
                    $app->make(Repository::class)->set('database.default', 'bench');
                    $app->make(Repository::class)->set('database.connections.bench', $connection);
                    $app->make(Repository::class)->set('app.key', 'base64:'.base64_encode(str_repeat('b', 32)));
                    $app->make(Repository::class)->set('packman.schema.auto_load_migrations', true);
                });
            },
            options: ['extra' => ['providers' => $providers]],
        );
    }

    /** @return array<string, mixed> */
    public static function connection(): array
    {
        $driver = Values::environment('DB_CONNECTION', 'sqlite');

        if ($driver === 'sqlite') {
            return ['driver' => 'sqlite', 'database' => Values::environment('DB_DATABASE', ':memory:'), 'prefix' => '', 'foreign_key_constraints' => true];
        }

        return [
            'driver' => $driver,
            'host' => Values::environment('DB_HOST', '127.0.0.1'),
            'port' => Values::environment('DB_PORT', $driver === 'pgsql' ? '5432' : '3306'),
            'database' => Values::environment('DB_DATABASE', 'chatom_bench'),
            'username' => Values::environment('DB_USERNAME', 'bench'),
            'password' => Values::environment('DB_PASSWORD', 'bench'),
            'charset' => $driver === 'pgsql' ? 'utf8' : 'utf8mb4',
            'prefix' => '',
            'schema' => 'public',
        ];
    }
}
