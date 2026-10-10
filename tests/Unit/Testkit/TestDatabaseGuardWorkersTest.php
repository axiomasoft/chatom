<?php

declare(strict_types=1);

use Chatom\Testkit\Exceptions\UnsafeTestDatabaseException;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;

$keys = ['DB_CONNECTION', 'DB_DATABASE', 'DB_HOST', 'DB_USERNAME', 'TEST_TOKEN', 'CHATOM_TEST_DB_PER_PROCESS'];
$saved = [];
$savedEnv = [];
$savedDotenv = [];

beforeEach(function () use ($keys, &$saved, &$savedEnv, &$savedDotenv): void {
    foreach ($keys as $key) {
        $saved[$key] = $_SERVER[$key] ?? null;
        // A real ParaTest worker exports TEST_TOKEN as a process env var; envValue() falls
        // through getenv() once $_SERVER is unset, so the real worker token would otherwise
        // leak into these mocked scenarios. Clear and restore it alongside $_SERVER.
        $savedEnv[$key] = getenv($key);
        // Laravel's Env repository also reads $_ENV, where a worker's token is visible too.
        $savedDotenv[$key] = $_ENV[$key] ?? null;
        unset($_SERVER[$key], $_ENV[$key]);
        putenv($key);
    }
    $_SERVER['DB_CONNECTION'] = 'pgsql';
    $_SERVER['DB_DATABASE'] = 'chatom_run_test';
});

afterEach(function () use ($keys, &$saved, &$savedEnv, &$savedDotenv): void {
    foreach ($keys as $key) {
        if ($saved[$key] === null) {
            unset($_SERVER[$key]);
        } else {
            $_SERVER[$key] = $saved[$key];
        }

        if ($savedDotenv[$key] === null) {
            unset($_ENV[$key]);
        } else {
            $_ENV[$key] = $savedDotenv[$key];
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
