<?php

declare(strict_types=1);

use Chatom\Testkit\Exceptions\UnsafeTestDatabaseException;
use Chatom\Testkit\Internal\Errors\TestkitProblemDefinitions;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Packman\Errors\Enums\ErrorCategory;
use Packman\Errors\Exceptions\CodedException;

beforeEach(function (): void {
    $this->guardEnvironment = [];
    foreach (['APP_ENV', TestDatabaseGuard::OPT_IN_ENV, TestDatabaseGuard::PACKMAN_OPT_IN_ENV] as $key) {
        $this->guardEnvironment[$key] = [
            'server' => $_SERVER[$key] ?? null,
            'env' => $_ENV[$key] ?? null,
            'getenv' => getenv($key),
        ];
        unset($_ENV[$key]);
        putenv($key);
        $_SERVER[$key] = $key === 'APP_ENV' ? 'testing' : '1';
    }
});

afterEach(function (): void {
    foreach ($this->guardEnvironment as $key => $saved) {
        if ($saved['server'] === null) {
            unset($_SERVER[$key]);
        } else {
            $_SERVER[$key] = $saved['server'];
        }

        if ($saved['env'] === null) {
            unset($_ENV[$key]);
        } else {
            $_ENV[$key] = $saved['env'];
        }

        if ($saved['getenv'] === false) {
            putenv($key);
        } else {
            putenv($key.'='.$saved['getenv']);
        }
    }
});

it('describes unsafe test databases without exposing connection diagnostics', function (): void {
    $exception = new UnsafeTestDatabaseException('Refusing a private database connection.');
    $descriptor = $exception->errorDescriptor();
    $definitions = iterator_to_array((new TestkitProblemDefinitions)->definitions());

    expect($exception)->toBeInstanceOf(RuntimeException::class)
        ->toBeInstanceOf(CodedException::class)
        ->and($exception->getMessage())->toBe('Refusing a private database connection.')
        ->and($descriptor->code)->toBe('testkit.unsafe_database')
        ->and($descriptor->category)->toBe(ErrorCategory::Internal)
        ->and($descriptor->retryable)->toBeFalse()
        ->and($descriptor->details)->toBe([])
        ->and($definitions[0]->code)->toBe($descriptor->errorCode);
});

it('accepts a configured local disposable server identity without opening a connection', function (string $driver): void {
    TestDatabaseGuard::assertConfiguredIdentity(['driver' => $driver, 'host' => '127.0.0.1', 'database' => 'chatom_audit_test']);
    expect(true)->toBeTrue();
})->with(['pgsql', 'mysql']);

it('refuses unsafe identities before opening a connection', function (array $changes, string $reason): void {
    $config = ['driver' => 'pgsql', 'host' => '127.0.0.1', 'database' => 'chatom_audit_test', ...$changes];
    expect(fn () => TestDatabaseGuard::assertConfiguredIdentity($config))->toThrow(UnsafeTestDatabaseException::class, $reason);
})->with([
    'in-memory driver' => [['driver' => 'sqlite'], 'non-server profile'],
    'system database' => [['database' => 'postgres'], 'system or empty database'],
    'empty database' => [['database' => ''], 'system or empty database'],
    'production database' => [['database' => 'chatom'], 'test identity'],
    'production_test blocklist' => [['database' => 'production_test'], 'production/staging pattern'],
    'staging_test blocklist' => [['database' => 'staging_test'], 'production/staging pattern'],
    'prod_test blocklist' => [['database' => 'prod_test'], 'production/staging pattern'],
    'live_test blocklist' => [['database' => 'live_test'], 'production/staging pattern'],
    'remote host' => [['host' => 'production.example'], 'local test endpoint'],
]);

it('requires the explicit destructive test opt-in even for a test database', function (): void {
    $_SERVER[TestDatabaseGuard::OPT_IN_ENV] = '0';
    $_SERVER[TestDatabaseGuard::PACKMAN_OPT_IN_ENV] = '0';
    expect(fn () => TestDatabaseGuard::assertConfiguredIdentity(['driver' => 'pgsql', 'host' => '127.0.0.1', 'database' => 'chatom_audit_test']))
        ->toThrow(UnsafeTestDatabaseException::class, 'missing test-only opt-in');
});

it('accepts PACKMAN_TEST_DESTRUCTIVE_OPT_IN alone on a safe test database while still blocking production_test', function (): void {
    unset($_SERVER[TestDatabaseGuard::OPT_IN_ENV]);
    $_SERVER[TestDatabaseGuard::PACKMAN_OPT_IN_ENV] = '1';

    TestDatabaseGuard::assertConfiguredIdentity(['driver' => 'pgsql', 'host' => '127.0.0.1', 'database' => 'chatom_test']);
    expect(TestDatabaseGuard::isTestDatabaseName('production_test'))->toBeFalse();

    expect(fn () => TestDatabaseGuard::assertConfiguredIdentity(['driver' => 'pgsql', 'host' => '127.0.0.1', 'database' => 'production_test']))
        ->toThrow(UnsafeTestDatabaseException::class, 'production/staging pattern');
});

it('refuses destructive work outside the testing environment', function (): void {
    $_SERVER['APP_ENV'] = 'production';
    expect(fn () => TestDatabaseGuard::assertConfiguredIdentity(['driver' => 'pgsql', 'host' => '127.0.0.1', 'database' => 'chatom_audit_test']))
        ->toThrow(UnsafeTestDatabaseException::class, 'APP_ENV');
});

it('enables foreign keys in the SQLite profile', function (): void {
    $before = $_SERVER['DB_CONNECTION'] ?? null;
    $_SERVER['DB_CONNECTION'] = 'sqlite';

    try {
        expect(TestDatabaseGuard::connectionConfigFromEnvironment()['foreign_key_constraints'])->toBeTrue();
    } finally {
        if ($before === null) {
            unset($_SERVER['DB_CONNECTION']);
        } else {
            $_SERVER['DB_CONNECTION'] = $before;
        }
    }
});
