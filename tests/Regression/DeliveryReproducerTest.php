<?php

declare(strict_types=1);

use Chatom\Tests\Support\Concurrency\ConcurrencyScenario;
use Chatom\Tests\Support\Database\TestDatabaseGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function delivHarnessConfig(): array
{
    return TestDatabaseGuard::connectionConfigFromEnvironment();
}

/**
 * Claim that commits `dispatched` before fan-out must remain recoverable after
 * SIGKILL. Correct: the row is still pending or at least one destination exists.
 */
it('REG-N02: crash after claim and before fan-out leaves recoverable work', function (): void {
    $scenario = ConcurrencyScenario::open('reg-n02', delivHarnessConfig())
        ->deadlineMs(8_000);
    $run = $scenario->runId;
    $outbox = 'chatom_reg_outbox_'.$run;
    $deliveries = 'chatom_reg_deliveries_'.$run;
    $pdo = $scenario->coordinator();
    $pdo->exec("create table {$outbox} (id integer primary key, status text not null)");
    $pdo->exec("insert into {$outbox} (id, status) values (1, 'pending')");
    $pdo->exec("create table {$deliveries} (id integer generated always as identity primary key, outbox_id integer not null)");

    $outcomes = $scenario
        ->actor('A', [
            ['op' => 'begin'],
            ['op' => 'exec', 'sql' => "update {$outbox} set status = 'dispatched' where id = 1"],
            ['op' => 'commit'],
            ['op' => 'arrive', 'barrier' => 'ready'],
            ['op' => 'wait_release', 'barrier' => 'ready'],
            ['op' => 'exec', 'sql' => "insert into {$deliveries} (outbox_id) values (1)"],
        ])
        ->actor('B', [
            ['op' => 'begin'],
            ['op' => 'arrive', 'barrier' => 'ready'],
            ['op' => 'wait_release', 'barrier' => 'ready'],
            ['op' => 'commit'],
        ])
        ->crashAtReady('A');

    expect($outcomes['A']->status)->toBe('crashed')
        ->and($outcomes['A']->backendPid)->not->toBe($outcomes['B']->backendPid)
        ->and($outcomes['A']->message)->toContain('SIGKILL');

    $status = (string) $pdo->query("select status from {$outbox} where id = 1")->fetchColumn();
    $count = (int) $pdo->query("select count(*) from {$deliveries}")->fetchColumn();

    if ($status !== 'pending' && $count === 0) {
        expect("dispatched-without-fanout status={$status} deliveries={$count}")->toBe('recoverable');
    }

    expect($status === 'pending' || $count > 0)->toBeTrue();
})->skip(
    ! TestDatabaseGuard::isPostgresProfile(),
    TestDatabaseGuard::SQLITE_SKIP_REASON,
);

/**
 * Concurrent rejoin of one member must leave member_count equal to one active
 * row, not a lost-update double increment.
 */
it('REG-CH-007: concurrent rejoin keeps member_count aligned with the active roster', function (): void {
    $scenario = ConcurrencyScenario::open('reg-ch007', delivHarnessConfig());
    $run = $scenario->runId;
    $channels = 'chatom_reg_channels_'.$run;
    $members = 'chatom_reg_members_'.$run;
    $pdo = $scenario->coordinator();
    $pdo->exec("create table {$channels} (id text primary key, member_count integer not null)");
    $pdo->exec("create table {$members} (channel_id text not null, user_id text not null, left_at timestamptz, unique (channel_id, user_id))");
    $pdo->exec("insert into {$channels} (id, member_count) values ('c1', 0)");
    $pdo->exec("insert into {$members} (channel_id, user_id, left_at) values ('c1', 'u1', now())");

    $outcomes = $scenario
        ->actor('A', [
            ['op' => 'begin'],
            ['op' => 'arrive', 'barrier' => 'ready'],
            ['op' => 'wait_release', 'barrier' => 'ready'],
            ['op' => 'exec', 'sql' => "update {$members} set left_at = null where channel_id = 'c1' and user_id = 'u1'"],
            ['op' => 'exec', 'sql' => "update {$channels} set member_count = member_count + 1 where id = 'c1'"],
            ['op' => 'commit'],
        ])
        ->actor('B', [
            ['op' => 'begin'],
            ['op' => 'arrive', 'barrier' => 'ready'],
            ['op' => 'wait_release', 'barrier' => 'ready'],
            ['op' => 'exec', 'sql' => "update {$members} set left_at = null where channel_id = 'c1' and user_id = 'u1'"],
            ['op' => 'exec', 'sql' => "update {$channels} set member_count = member_count + 1 where id = 'c1'"],
            ['op' => 'commit'],
        ])
        ->run();

    expect($outcomes['A']->backendPid)->not->toBe($outcomes['B']->backendPid)
        ->and($outcomes['A']->status)->toBe('committed')
        ->and($outcomes['B']->status)->toBe('committed');

    $count = (int) $pdo->query("select member_count from {$channels} where id = 'c1'")->fetchColumn();
    $active = (int) $pdo->query("select count(*) from {$members} where left_at is null")->fetchColumn();

    expect($count)->toBe(1)
        ->and($active)->toBe(1);
})->skip(
    ! TestDatabaseGuard::isPostgresProfile(),
    TestDatabaseGuard::SQLITE_SKIP_REASON,
);
