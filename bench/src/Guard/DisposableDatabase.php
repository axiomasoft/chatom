<?php

declare(strict_types=1);

namespace Chatom\Bench\Guard;

use Chatom\Bench\Results\Values;
use RuntimeException;

/** Refuses destructive bench work against a database that is not disposable. */
final class DisposableDatabase
{
    private const array ALLOWED_HOSTS = ['127.0.0.1', 'localhost', '::1', 'pg', 'postgres', 'mysql'];

    /** @param array<string, mixed> $config */
    public static function assertSafe(array $config): void
    {
        $driver = Values::string($config['driver'] ?? '');
        $database = Values::string($config['database'] ?? '');

        if ($driver === 'sqlite' && ($database === ':memory:' || str_ends_with($database, '_bench.sqlite'))) {
            return;
        }

        if (! str_ends_with($database, '_bench') && ! str_ends_with($database, '_test')) {
            throw new RuntimeException("Bench refuses database [{$database}]: name must end with _bench or _test.");
        }

        if (! in_array(Values::string($config['host'] ?? ''), self::ALLOWED_HOSTS, true)) {
            throw new RuntimeException('Bench refuses a non-local database host.');
        }
    }
}
