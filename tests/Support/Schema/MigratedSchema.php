<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Schema;

use Chatom\Schema\Internal\Data\CompiledSchema;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Orchestra\Testbench\Attributes\ResetRefreshDatabaseState;

/**
 * The schema RefreshDatabase migrated in this process. RefreshDatabase suites reuse that migration and isolate each test
 * in a transaction; a suite compiling another schema (spaces, id strategy, connection) gets a fresh migration instead.
 */
final class MigratedSchema
{
    private static ?string $key = null;

    public static function prepare(CompiledSchema $schema, string $defaultConnection): void
    {
        $key = hash('sha256', serialize([$defaultConnection, $schema]));

        if (RefreshDatabaseState::$migrated && self::$key !== $key) {
            ResetRefreshDatabaseState::run();
        }
        self::$key = $key;
    }

    /** The schema was rolled back or wiped: the next RefreshDatabase test migrates from scratch. */
    public static function forget(): void
    {
        ResetRefreshDatabaseState::run();
        self::$key = null;
    }
}
