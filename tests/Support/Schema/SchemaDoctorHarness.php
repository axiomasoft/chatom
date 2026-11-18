<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Schema;

use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Tests\TestCase;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Sync + migrate of the `sales` fixture space and doctor/repair/uninstall calls, for the doctor test files. */
final class SchemaDoctorHarness
{
    /**
     * @param  list<SchemaComponent>|null  $components
     * @param  list<string>  $spaces
     */
    public static function boot(Application $app, ?array $components = null, array $spaces = ['sales']): string
    {
        CompilesTestSpaces::reset();
        self::dropRealTables($spaces);
        CompilesTestSpaces::bind($app, $spaces, $components ?? CompilesTestSpaces::richComponents());
        $directory = CompilesTestSpaces::directory($app);
        $app['migrator']->path($directory);
        Artisan::call('chatom:schema:sync');

        return $directory;
    }

    /** @param  list<string>  $spaces */
    public static function dropRealTables(array $spaces): void
    {
        foreach ($spaces as $space) {
            SchemaDump::dropPrefixed(DB::connection('testing'), $space.'_');

            if (Schema::hasTable('migrations')) {
                DB::table('migrations')->where('migration', 'like', "%_chatom_{$space}_%")->delete();
            }
        }
    }

    public static function shutdown(string $directory): void
    {
        self::dropRealTables(['sales', 'tforum']);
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

    /** True on the server families whose catalog modifiers are proven (PostgreSQL 16/17/18, MySQL 8.4/9.7). */
    public static function provable(): bool
    {
        $connection = DB::connection('testing');
        $version = $connection->getServerVersion();

        return ($connection->getDriverName() === 'pgsql' && (str_starts_with($version, '16.') || str_starts_with($version, '17.') || str_starts_with($version, '18.')))
            || ($connection->getDriverName() === 'mysql' && (str_starts_with($version, '8.4.') || str_starts_with($version, '9.7.')));
    }

    /**
     * Table names of the testing connection's own database, sorted. Without a schema MySQL lists the tables of every
     * database on the server, and parallel workers each keep one there.
     *
     * @return list<string>
     */
    public static function tables(): array
    {
        $connection = DB::connection('testing');
        $schema = $connection->getDriverName() === 'mysql' ? $connection->getDatabaseName() : null;
        $tables = $connection->getSchemaBuilder()->getTableListing($schema, schemaQualified: false);
        sort($tables);

        return $tables;
    }

    /** @return array{0: int, 1: string} */
    public static function command(string $name, array $options): array
    {
        $code = Artisan::call($name, $options);

        return [$code, Artisan::output()];
    }

    /** Name of the only CHECK ('c') or foreign key ('f') constraint of a table. */
    public static function constraintName(string $table, string $type): string
    {
        if (self::driver() === 'pgsql') {
            return DB::selectOne('select conname as name from pg_constraint where contype = ? and conrelid = ?::regclass', [$type, $table])->name;
        }

        return DB::selectOne('select constraint_name as name from information_schema.table_constraints where table_schema = database() and table_name = ? and constraint_type = ?', [$table, $type === 'c' ? 'CHECK' : 'FOREIGN KEY'])->name;
    }

    /** Drops the named constraint and adds it back with another definition (same name, different shape). */
    public static function redefineConstraint(string $table, string $type, string $definition): void
    {
        $name = self::constraintName($table, $type);
        $drop = match (true) {
            self::driver() === 'pgsql' => "drop constraint \"{$name}\"",
            $type === 'c' => "drop check `{$name}`",
            default => "drop foreign key `{$name}`",
        };
        $quoted = self::driver() === 'pgsql' ? "\"{$name}\"" : "`{$name}`";

        DB::statement("alter table {$table} {$drop}");
        DB::statement("alter table {$table} add constraint {$quoted} {$definition}");
    }

    /** @return list<string> doctor finding lines that name the table */
    public static function findingsFor(string $table): array
    {
        return array_values(array_filter(self::doctor()[1], static fn (string $line): bool => str_contains($line, $table)));
    }

    /** The real default and forum spaces of the test application (the journal and tables RefreshDatabase would create). */
    public static function migrateApplication(): void
    {
        Artisan::call('migrate');
    }

    /** Rolls the application spaces back through their own down() steps, so PostgreSQL keeps no function behind. */
    public static function resetApplication(): void
    {
        // A shared-baseline test leaves the application schema in place: the next test restores it, which is the reset.
        if (TestCase::$sharedBaseline) {
            return;
        }

        if (Schema::hasTable('migrations')) {
            Artisan::call('migrate:reset');
        }
    }
}
