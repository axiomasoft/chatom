<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Named connections for P03.3 isolation proof. SQLite uses disposable files
 * (the supported SQLite profile). PostgreSQL uses a dedicated schema on the
 * guarded test database. Neither mutates `database.default`.
 */
final class IsolatedSpaceDatabase
{
    /** @var list<string> */
    private static array $sqliteFiles = [];

    /** @var list<string> */
    private static array $sqliteConnections = [];

    /** @var list<array{connection: string, schema: string}> */
    private static array $postgresSchemas = [];

    public static function register(string $name): void
    {
        if (TestDatabaseGuard::isPostgresProfile()) {
            self::registerPostgresSchema($name);

            return;
        }

        self::registerSqliteFile($name);
    }

    public static function forget(string $name): void
    {
        DB::purge($name);
        config()->offsetUnset("database.connections.{$name}");
    }

    public static function tearDown(): void
    {
        foreach (self::$postgresSchemas as $entry) {
            try {
                DB::connection($entry['connection'])->statement(
                    'DROP SCHEMA IF EXISTS '.$entry['schema'].' CASCADE',
                );
            } catch (Throwable) {
            }

            self::forget($entry['connection']);
        }

        self::$postgresSchemas = [];

        foreach (self::$sqliteConnections as $name) {
            self::forget($name);
        }

        self::$sqliteConnections = [];

        foreach (self::$sqliteFiles as $path) {
            if (is_file($path)) {
                File::delete($path);
            }
        }

        self::$sqliteFiles = [];
    }

    private static function registerSqliteFile(string $name): void
    {
        $path = sys_get_temp_dir().'/chatom_'.$name.'_'.uniqid('', true).'.sqlite';
        File::put($path, '');
        self::$sqliteFiles[] = $path;
        self::$sqliteConnections[] = $name;

        config()->set("database.connections.{$name}", [
            'driver' => 'sqlite',
            'database' => $path,
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);

        DB::purge($name);
        DB::reconnect($name);
    }

    private static function registerPostgresSchema(string $name): void
    {
        $schema = 'chatom_'.$name.'_'.bin2hex(random_bytes(4));
        $config = TestDatabaseGuard::connectionConfigFromEnvironment();
        $config['search_path'] = $schema;

        config()->set("database.connections.{$name}", $config);
        DB::purge($name);
        DB::connection($name)->statement('CREATE SCHEMA IF NOT EXISTS '.$schema);
        self::$postgresSchemas[] = ['connection' => $name, 'schema' => $schema];
    }
}
