<?php

declare(strict_types=1);

use Chatom\Testkit\Exceptions\BarrierTimeoutException;
use Chatom\Testkit\Exceptions\SharedConnectionDetectedException;
use Chatom\Testkit\Exceptions\UnsafeTestDatabaseException;
use Chatom\Testkit\Internal\Services\ConcurrencyScenario;
use Chatom\Testkit\Internal\Services\PhysicalConnection;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Illuminate\Support\Facades\DB;

function harnessConfig(): array
{
    return TestDatabaseGuard::connectionConfigFromEnvironment();
}

function withEnv(string $key, ?string $value, Closure $callback): mixed
{
    $previousServer = $_SERVER[$key] ?? null;
    $previousEnv = $_ENV[$key] ?? null;
    $previousGet = getenv($key);

    if ($value === null) {
        unset($_SERVER[$key], $_ENV[$key]);
        putenv($key);
    } else {
        $_SERVER[$key] = $value;
        $_ENV[$key] = $value;
        putenv($key.'='.$value);
    }

    try {
        return $callback();
    } finally {
        if ($previousServer === null) {
            unset($_SERVER[$key]);
        } else {
            $_SERVER[$key] = $previousServer;
        }

        if ($previousEnv === null) {
            unset($_ENV[$key]);
        } else {
            $_ENV[$key] = $previousEnv;
        }

        if ($previousGet === false) {
            putenv($key);
        } else {
            putenv($key.'='.$previousGet);
        }
    }
}

function pgsqlLookingConfig(array $overrides = []): array
{
    return array_merge([
        'driver' => 'pgsql',
        'host' => '127.0.0.1',
        'port' => 5432,
        'database' => 'chatom_test',
        'username' => 'chatom',
        'password' => 'secret',
    ], $overrides);
}

it('rejects the default sqlite profile before destructive work', function (): void {
    expect(fn () => TestDatabaseGuard::assertSafeForDestructiveWork([
        'driver' => 'sqlite',
        'database' => ':memory:',
        'host' => '127.0.0.1',
        'port' => 0,
    ]))->toThrow(UnsafeTestDatabaseException::class, 'non-server profile');
});

it('rejects a missing test-only opt-in even when the database name ends with _test', function (): void {
    withEnv(TestDatabaseGuard::OPT_IN_ENV, null, function (): void {
        withEnv(TestDatabaseGuard::PACKMAN_OPT_IN_ENV, null, function (): void {
            expect(fn () => TestDatabaseGuard::assertConfiguredIdentity(pgsqlLookingConfig()))
                ->toThrow(UnsafeTestDatabaseException::class, 'opt-in');
        });
    });
});

it('rejects a non-testing application environment before connecting', function (): void {
    withEnv('APP_ENV', 'production', function (): void {
        expect(fn () => TestDatabaseGuard::assertConfiguredIdentity(pgsqlLookingConfig()))
            ->toThrow(UnsafeTestDatabaseException::class, 'APP_ENV');
    });
});

it('rejects an unsafe host even when the database name looks like a test identity', function (): void {
    expect(fn () => TestDatabaseGuard::assertConfiguredIdentity(pgsqlLookingConfig([
        'host' => 'db.prod.internal',
    ])))->toThrow(UnsafeTestDatabaseException::class, 'host');
});

it('rejects a system database whose name does not prove test identity', function (): void {
    expect(fn () => TestDatabaseGuard::assertConfiguredIdentity(pgsqlLookingConfig([
        'database' => 'postgres',
    ])))->toThrow(UnsafeTestDatabaseException::class, 'system');
});

it('skips PostgreSQL concurrency proof on the default sqlite profile with an explicit reason', function (): void {
    if (TestDatabaseGuard::isPostgresProfile()) {
        expect(TestDatabaseGuard::isPostgresProfile())->toBeTrue();

        return;
    }

    expect(TestDatabaseGuard::PGSQL_ONLY_REASON)->toContain('not applicable on this driver')
        ->and(TestDatabaseGuard::SQLITE_SKIP_REASON)->toContain('SQLite cannot provide that proof');
})->skip(
    TestDatabaseGuard::isPostgresProfile(),
    'This skip-reason assertion is for the default sqlite profile; PostgreSQL runs the live harness instead.',
);

it('two process actors expose distinct backend PIDs and meet a named barrier', function (): void {
    $scenario = ConcurrencyScenario::open('two-pids', harnessConfig())
        ->isolation('read committed')
        ->deadlineMs(8_000)
        ->actor('A', [
            ['op' => 'begin'],
            ['op' => 'arrive', 'barrier' => 'ready'],
            ['op' => 'wait_release', 'barrier' => 'ready'],
            ['op' => 'commit'],
        ])
        ->actor('B', [
            ['op' => 'begin'],
            ['op' => 'arrive', 'barrier' => 'ready'],
            ['op' => 'wait_release', 'barrier' => 'ready'],
            ['op' => 'commit'],
        ]);

    $first = $scenario->run(releaseOrder: ['A', 'B']);
    expect($first['A']->backendPid)->not->toBe($first['B']->backendPid)
        ->and($first['A']->status)->toBe('committed')
        ->and($first['B']->status)->toBe('committed');

    $repeat = ConcurrencyScenario::open('two-pids-repeat', harnessConfig())
        ->actor('A', [
            ['op' => 'begin'],
            ['op' => 'arrive', 'barrier' => 'ready'],
            ['op' => 'wait_release', 'barrier' => 'ready'],
            ['op' => 'commit'],
        ])
        ->actor('B', [
            ['op' => 'begin'],
            ['op' => 'arrive', 'barrier' => 'ready'],
            ['op' => 'wait_release', 'barrier' => 'ready'],
            ['op' => 'commit'],
        ])
        ->run();

    expect($repeat['A']->backendPid)->not->toBe($repeat['B']->backendPid);
})->skip(
    ! TestDatabaseGuard::isPostgresProfile(),
    TestDatabaseGuard::PGSQL_ONLY_REASON,
);

it('a staged insert and controlled release select the unique-winner without sleeps', function (): void {
    $scenario = ConcurrencyScenario::open('unique-winner', harnessConfig())
        ->isolation('read committed')
        ->deadlineMs(8_000);
    $table = $scenario->createRaceTable();

    $outcomes = $scenario
        ->actor('A', [
            ['op' => 'begin'],
            ['op' => 'exec', 'sql' => "insert into {$table} (k, actor) values ('same', 'A')"],
            ['op' => 'arrive', 'barrier' => 'ready'],
            ['op' => 'wait_release', 'barrier' => 'ready'],
            ['op' => 'commit'],
        ])
        ->actor('B', [
            ['op' => 'begin'],
            ['op' => 'arrive', 'barrier' => 'ready'],
            ['op' => 'wait_release', 'barrier' => 'ready'],
            ['op' => 'exec', 'sql' => "insert into {$table} (k, actor) values ('same', 'B')"],
            ['op' => 'commit'],
        ])
        ->run(releaseOrder: ['A', 'B']);

    expect($outcomes['A']->backendPid)->not->toBe($outcomes['B']->backendPid)
        ->and($outcomes['A']->status)->toBe('committed')
        ->and($outcomes['B']->status)->toBe('unique_violation')
        ->and($outcomes['B']->sqlstate)->toBe('23505');

    $count = (int) $scenario->coordinator()->query("select count(*) from {$table}")->fetchColumn();
    $winner = (string) $scenario->coordinator()->query("select actor from {$table}")->fetchColumn();
    expect($count)->toBe(1)->and($winner)->toBe('A');
})->skip(
    ! TestDatabaseGuard::isPostgresProfile(),
    TestDatabaseGuard::PGSQL_ONLY_REASON,
);

it('a deliberately unreleased barrier times out, cleans up and fails diagnostically', function (): void {
    $scenario = ConcurrencyScenario::open('unreleased', harnessConfig())
        ->deadlineMs(1_500)
        ->lockTimeoutMs(4_000)
        ->actor('A', [
            ['op' => 'begin'],
            ['op' => 'arrive', 'barrier' => 'ready'],
            ['op' => 'wait_release', 'barrier' => 'ready'],
            ['op' => 'commit'],
        ])
        ->actor('B', [
            ['op' => 'begin'],
            ['op' => 'arrive', 'barrier' => 'ready'],
            ['op' => 'wait_release', 'barrier' => 'ready'],
            ['op' => 'commit'],
        ]);

    expect(fn () => $scenario->run(release: false))
        ->toThrow(BarrierTimeoutException::class);

    expect($scenario->leftoverHarnessBackends())->toBe([]);
})->skip(
    ! TestDatabaseGuard::isPostgresProfile(),
    TestDatabaseGuard::PGSQL_ONLY_REASON,
);

it('a killed worker leaves no hanging child or open test transaction', function (): void {
    $scenario = ConcurrencyScenario::open('crash', harnessConfig())
        ->deadlineMs(8_000);
    $table = $scenario->createLockTable();

    $outcomes = $scenario
        ->actor('A', [
            ['op' => 'begin'],
            ['op' => 'exec', 'sql' => "select v from {$table} where id = 1 for update"],
            ['op' => 'arrive', 'barrier' => 'ready'],
            ['op' => 'wait_release', 'barrier' => 'ready'],
            ['op' => 'commit'],
        ])
        ->actor('B', [
            ['op' => 'begin'],
            ['op' => 'arrive', 'barrier' => 'ready'],
            ['op' => 'wait_release', 'barrier' => 'ready'],
            ['op' => 'exec', 'sql' => "update {$table} set v = 'free' where id = 1"],
            ['op' => 'commit'],
        ])
        ->crashAtReady('A');

    expect($outcomes['A']->status)->toBe('crashed')
        ->and($outcomes['B']->status)->toBe('committed')
        ->and($outcomes['A']->backendPid)->not->toBe($outcomes['B']->backendPid);

    $value = (string) $scenario->coordinator()->query("select v from {$table} where id = 1")->fetchColumn();
    expect($value)->toBe('free');
    expect($scenario->leftoverHarnessBackends())->toBe([]);
})->skip(
    ! TestDatabaseGuard::isPostgresProfile(),
    TestDatabaseGuard::PGSQL_ONLY_REASON,
);

it('cleanup reaps work and auxiliary backends while protecting other sessions', function (): void {
    $config = harnessConfig();
    $scenario = ConcurrencyScenario::open('cleanup-ownership', $config);
    $neighbor = ConcurrencyScenario::open('cleanup-neighbor', $config);
    $parentPid = (int) $scenario->coordinator()->query('select pg_backend_pid()')->fetchColumn();
    $neighborPid = (int) $neighbor->coordinator()->query('select pg_backend_pid()')->fetchColumn();
    $names = [
        'work' => 'chatom-harness-'.$scenario->runId.'-A',
        'auxiliary' => 'chatom-harness-'.$scenario->runId.'-A-coord',
        'similar_run' => 'chatom-harness-'.$scenario->runId.'0-A',
        'other_project' => 'other-project-harness',
    ];
    $connections = [];
    $pids = [];
    foreach ($names as $key => $name) {
        $connection = TestDatabaseGuard::connect($config);
        $connection->exec('set application_name = '.$connection->quote($name));
        $connections[$key] = $connection;
        $pids[$key] = (int) $connection->query('select pg_backend_pid()')->fetchColumn();
    }

    expect(array_column($scenario->leftoverHarnessBackends(), 'application_name'))
        ->toEqualCanonicalizing([$names['work'], $names['auxiliary']]);

    $scenario->barrier()->terminateBackends([$parentPid, $neighborPid, $pids['similar_run'], $pids['other_project']]);

    expect($scenario->leftoverHarnessBackends())->toBe([]);
    $statement = $scenario->coordinator()->prepare('select pid from pg_stat_activity where pid in (:work, :auxiliary)');
    $statement->execute(['work' => $pids['work'], 'auxiliary' => $pids['auxiliary']]);
    expect($statement->fetchAll(PDO::FETCH_ASSOC))->toBe([])
        ->and((int) $scenario->coordinator()->query('select pg_backend_pid()')->fetchColumn())->toBe($parentPid)
        ->and((int) $neighbor->coordinator()->query('select pg_backend_pid()')->fetchColumn())->toBe($neighborPid)
        ->and((int) $connections['similar_run']->query('select pg_backend_pid()')->fetchColumn())->toBe($pids['similar_run'])
        ->and((int) $connections['other_project']->query('select pg_backend_pid()')->fetchColumn())->toBe($pids['other_project']);
})->skip(
    ! TestDatabaseGuard::isPostgresProfile(),
    TestDatabaseGuard::PGSQL_ONLY_REASON,
);

it('detects a negative control that reuses one physical connection', function (): void {
    $one = new PhysicalConnection(harnessConfig());
    $pid = $one->backendPid();

    expect(fn () => PhysicalConnection::assertIndependentBackendPids($pid, $pid))
        ->toThrow(SharedConnectionDetectedException::class);

    $laravelA = DB::connection('testing')->getPdo();
    $laravelB = DB::connection('testing')->getPdo();
    expect(spl_object_id($laravelA))->toBe(spl_object_id($laravelB));

    $fresh = new PhysicalConnection(harnessConfig());
    PhysicalConnection::assertIndependentBackendPids($one->backendPid(), $fresh->backendPid());
})->skip(
    ! TestDatabaseGuard::isPostgresProfile(),
    TestDatabaseGuard::PGSQL_ONLY_REASON,
);
