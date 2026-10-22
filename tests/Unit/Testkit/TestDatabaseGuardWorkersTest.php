<?php

declare(strict_types=1);

use Chatom\Testkit\Exceptions\UnsafeTestDatabaseException;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;

$keys = ['DB_CONNECTION', 'DB_DATABASE', 'DB_HOST', 'DB_PORT', 'DB_USERNAME', 'DB_PASSWORD', 'TEST_TOKEN', 'CHATOM_TEST_DB_PER_PROCESS', 'APP_ENV', TestDatabaseGuard::OPT_IN_ENV];
$saved = [];
$savedEnv = [];
$savedDotenv = [];

beforeEach(function () use ($keys, &$saved, &$savedEnv, &$savedDotenv): void {
    foreach ($keys as $key) {
        $saved[$key] = ['present' => array_key_exists($key, $_SERVER), 'value' => $_SERVER[$key] ?? null];
        // A real ParaTest worker exports TEST_TOKEN as a process env var; envValue() falls
        // through getenv() once $_SERVER is unset, so the real worker token would otherwise
        // leak into these mocked scenarios. Clear and restore it alongside $_SERVER.
        $savedEnv[$key] = getenv($key);
        // Laravel's Env repository also reads $_ENV, where a worker's token is visible too.
        $savedDotenv[$key] = ['present' => array_key_exists($key, $_ENV), 'value' => $_ENV[$key] ?? null];
        unset($_SERVER[$key], $_ENV[$key]);
        putenv($key);
    }
    $_SERVER['DB_CONNECTION'] = 'pgsql';
    $_SERVER['DB_DATABASE'] = 'chatom_run_test';
});

afterEach(function () use ($keys, &$saved, &$savedEnv, &$savedDotenv): void {
    foreach ($keys as $key) {
        if (! $saved[$key]['present']) {
            unset($_SERVER[$key]);
        } else {
            $_SERVER[$key] = $saved[$key]['value'];
        }

        if (! $savedDotenv[$key]['present']) {
            unset($_ENV[$key]);
        } else {
            $_ENV[$key] = $savedDotenv[$key]['value'];
        }

        if ($savedEnv[$key] === false) {
            putenv($key);
        } else {
            putenv($key.'='.$savedEnv[$key]);
        }
    }
});

it('keeps the configured database outside a parallel worker', function (): void {
    expect(TestDatabaseGuard::connectionConfigFromEnvironment()['database'])->toBe('chatom_run_test');
});

it('gives every parallel worker its own test-suffixed database', function (): void {
    $_SERVER['CHATOM_TEST_DB_PER_PROCESS'] = '1';
    $_SERVER['TEST_TOKEN'] = '3';

    $database = TestDatabaseGuard::connectionConfigFromEnvironment()['database'];

    expect($database)->toBe('chatom_run_w3_test')
        ->and(TestDatabaseGuard::isTestDatabaseName($database))->toBeTrue();
});

it('refuses a parallel worker that would share the configured database', function (): void {
    $_SERVER['TEST_TOKEN'] = '3';

    expect(fn () => TestDatabaseGuard::connectionConfigFromEnvironment())->toThrow(UnsafeTestDatabaseException::class, 'one database each');
});

it('keeps the in-memory SQLite profile for parallel workers', function (): void {
    unset($_SERVER['DB_CONNECTION']);
    $_SERVER['TEST_TOKEN'] = '3';

    expect(TestDatabaseGuard::connectionConfigFromEnvironment()['driver'])->toBe('sqlite');
});

it('uses safe MySQL parameter defaults for unset empty and zero valued settings', function (?string $empty): void {
    $_SERVER['DB_CONNECTION'] = 'mysql';
    foreach (['DB_DATABASE', 'DB_HOST', 'DB_PORT', 'DB_USERNAME'] as $key) {
        if ($empty === null) {
            unset($_SERVER[$key]);
        } else {
            $_SERVER[$key] = $empty;
        }
    }

    expect(TestDatabaseGuard::connectionConfigFromEnvironment())->toBe([
        'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'chatom_test',
        'username' => 'root', 'password' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
        'prefix' => '', 'strict' => true, 'engine' => 'InnoDB',
    ]);
})->with(['unset' => [null], 'empty' => [''], 'zero' => ['0']]);

it('preserves explicit MySQL connection parameters without opening a connection', function (): void {
    $_SERVER['DB_CONNECTION'] = 'mysql';
    $_SERVER['DB_HOST'] = 'mysql';
    $_SERVER['DB_PORT'] = '3307';
    $_SERVER['DB_USERNAME'] = 'chatom_runner';
    $_SERVER['DB_PASSWORD'] = 'fixture-only-password';

    expect(TestDatabaseGuard::connectionConfigFromEnvironment())->toBe([
        'driver' => 'mysql', 'host' => 'mysql', 'port' => 3307, 'database' => 'chatom_run_test',
        'username' => 'chatom_runner', 'password' => 'fixture-only-password',
        'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true, 'engine' => 'InnoDB',
    ]);
});

it('assigns distinct MySQL databases to opted in parallel workers', function (): void {
    $_SERVER['DB_CONNECTION'] = 'mysql';
    $_SERVER['CHATOM_TEST_DB_PER_PROCESS'] = '1';
    $databases = [];
    foreach (['0', '3', '4'] as $token) {
        $_SERVER['TEST_TOKEN'] = $token;
        $databases[] = TestDatabaseGuard::connectionConfigFromEnvironment()['database'];
    }

    expect($databases)->toBe(['chatom_run_w0_test', 'chatom_run_w3_test', 'chatom_run_w4_test']);
    foreach ($databases as $database) {
        expect(TestDatabaseGuard::isTestDatabaseName($database))->toBeTrue();
    }
});

it('refuses MySQL parallel workers without the exact per process opt in', function (string $optIn): void {
    $_SERVER['DB_CONNECTION'] = 'mysql';
    $_SERVER['TEST_TOKEN'] = '3';
    $_SERVER['CHATOM_TEST_DB_PER_PROCESS'] = $optIn;

    expect(fn () => TestDatabaseGuard::connectionConfigFromEnvironment())->toThrow(UnsafeTestDatabaseException::class, 'one database each');
})->with(['missing' => [''], 'disabled' => ['0'], 'truthy string' => ['true']]);

it('rejects invalid MySQL identity values through the configuration only guard', function (string $key, array $value): void {
    $_SERVER['DB_CONNECTION'] = 'mysql';
    $_SERVER['APP_ENV'] = 'testing';
    $_SERVER[TestDatabaseGuard::OPT_IN_ENV] = '1';
    $config = TestDatabaseGuard::connectionConfigFromEnvironment();
    $config[$key] = $value;

    expect(fn () => TestDatabaseGuard::assertConfiguredIdentity($config))->toThrow(UnsafeTestDatabaseException::class, 'invalid database configuration value');
})->with([
    'array driver' => ['driver', ['mysql']],
    'array database' => ['database', ['chatom_run_test']],
    'array host' => ['host', ['127.0.0.1']],
]);
