<?php

declare(strict_types=1);

use Chatom\Testkit\Internal\Services\PhysicalConnection;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Chatom\Tests\Fixtures\Performance\PerformanceDataset;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;

// Every test here is skipped unless the suite runs on PostgreSQL. Say so up front: a skipped test still pays its set-up, and
// DatabaseMigrations alone rebuilds the whole schema before each test (seconds on a server engine).
$runsOnThisEngine = TestDatabaseGuard::isPostgresProfile();

if ($runsOnThisEngine) {
    uses(DatabaseMigrations::class);
} else {
    pest()->group('database-free');
}

beforeEach(function () use ($runsOnThisEngine): void {
    if (! $runsOnThisEngine) {
        return;
    }

    $this->dataset = new PerformanceDataset;
    $this->dataset->seed();
});

it('records independent-session lock wait on OPS-SEND and none on QRY-HISTORY', function (): void {
    $config = TestDatabaseGuard::connectionConfigFromEnvironment();
    TestDatabaseGuard::assertSafeForDestructiveWork($config);

    $sessionA = new PhysicalConnection($config);
    $sessionB = new PhysicalConnection($config);
    PhysicalConnection::assertIndependentBackendPids($sessionA->backendPid(), $sessionB->backendPid());

    $channelId = (string) $this->dataset->hotChannel->getKey();
    $pdoA = $sessionA->pdo();
    $pdoB = $sessionB->pdo();

    $pdoA->beginTransaction();
    $lock = $pdoA->prepare('select id from chatom_channels where id = ? for update');
    $lock->execute([$channelId]);

    $pdoB->exec("set lock_timeout = '200ms'");
    $blocked = false;

    try {
        $pdoB->beginTransaction();
        $competitor = $pdoB->prepare('select id from chatom_channels where id = ? for update');
        $competitor->execute([$channelId]);
    } catch (PDOException $exception) {
        $blocked = str_contains($exception->getMessage(), 'lock timeout')
            || str_contains($exception->getMessage(), 'LockNotAvailable');

        try {
            $pdoB->rollBack();
        } catch (Throwable) {
        }
    }

    expect($blocked)->toBeTrue();

    $historyWaited = false;
    $pdoB->exec("set lock_timeout = '200ms'");

    try {
        $history = $pdoB->prepare(
            'select id from chatom_messages where channel_id = ? order by position desc, id desc limit 20',
        );
        $history->execute([$channelId]);
        $history->fetchAll();
    } catch (PDOException) {
        $historyWaited = true;
    }

    expect($historyWaited)->toBeFalse();

    $pdoA->rollBack();
})->skip(! TestDatabaseGuard::isPostgresProfile(), TestDatabaseGuard::PGSQL_ONLY_REASON);

it('records SKIP LOCKED so a second due-claim session does not wait (QRY-OUTBOX-DUE)', function (): void {
    $config = TestDatabaseGuard::connectionConfigFromEnvironment();
    TestDatabaseGuard::assertSafeForDestructiveWork($config);

    $sessionA = new PhysicalConnection($config);
    $sessionB = new PhysicalConnection($config);
    PhysicalConnection::assertIndependentBackendPids($sessionA->backendPid(), $sessionB->backendPid());

    $pdoA = $sessionA->pdo();
    $pdoB = $sessionB->pdo();
    $pdoA->beginTransaction();
    $pdoA->exec(
        "select id from chatom_outbox where status in ('pending', 'open') and available_at <= now() order by available_at for update skip locked limit 100",
    );

    $pdoB->exec("set lock_timeout = '200ms'");
    $pdoB->beginTransaction();
    $waited = false;

    try {
        $claimed = $pdoB->query(
            "select id from chatom_outbox where status in ('pending', 'open') and available_at <= now() order by available_at for update skip locked limit 20",
        );
        expect($claimed)->not->toBeFalse();
        expect($claimed->fetchAll())->toBe([]);
    } catch (PDOException) {
        $waited = true;
    }

    expect($waited)->toBeFalse();
    $pdoA->rollBack();
    $pdoB->rollBack();
    expect(DB::getDriverName())->toBe('pgsql');
})->skip(! TestDatabaseGuard::isPostgresProfile(), TestDatabaseGuard::PGSQL_ONLY_REASON);
