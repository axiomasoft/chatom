<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Schema;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/** Sync + migrate of the `sales` fixture space and doctor/repair/uninstall calls, for the doctor test files. */
final class SchemaDoctorHarness
{
    public static function boot(Application $app, ?array $components = null): string
    {
        CompilesTestSpaces::reset();
        CompilesTestSpaces::bind($app, ['sales'], $components ?? CompilesTestSpaces::richComponents());
        $directory = CompilesTestSpaces::directory($app);
        $app['migrator']->path($directory);
        Artisan::call('chatom:schema:sync');

        return $directory;
    }

    public static function shutdown(string $directory): void
    {
        CompilesTestSpaces::reset();
        (new Filesystem)->deleteDirectory($directory);
    }

    public static function migrate(string $directory): int
    {
        return Artisan::call('migrate', ['--path' => $directory, '--realpath' => true]);
    }

    /** @return array{0: int, 1: list<string>} exit code and finding lines */
    public static function doctor(): array
    {
        $code = Artisan::call('chatom:schema:doctor', ['--space' => 'sales', '--json' => true]);
        $rows = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        return [$code, array_column($rows, 'finding')];
    }

    /** @return list<string> finding kinds other than the unverified ones SQLite always reports */
    public static function kinds(): array
    {
        $rows = json_decode((function (): string {
            Artisan::call('chatom:schema:doctor', ['--space' => 'sales', '--json' => true]);

            return Artisan::output();
        })(), true, flags: JSON_THROW_ON_ERROR);

        return array_values(array_unique(array_filter(array_column($rows, 'kind'), static fn (string $kind): bool => ! str_ends_with($kind, '-unverified'))));
    }

    public static function driver(): string
    {
        return DB::connection('testing')->getDriverName();
    }

    /** True on the server families whose catalog modifiers are proven (PostgreSQL 17, MySQL 8.4). */
    public static function provable(): bool
    {
        $connection = DB::connection('testing');
        $version = $connection->getServerVersion();

        return ($connection->getDriverName() === 'pgsql' && str_starts_with($version, '17.'))
            || ($connection->getDriverName() === 'mysql' && str_starts_with($version, '8.4.'));
    }

    /** @return array{0: int, 1: string} */
    public static function command(string $name, array $options): array
    {
        $code = Artisan::call($name, $options);

        return [$code, Artisan::output()];
    }
}
