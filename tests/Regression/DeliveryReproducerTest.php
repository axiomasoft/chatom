<?php

declare(strict_types=1);

use Chatom\Testkit\Internal\Services\ConcurrencyScenario;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Process\Process;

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
    TestDatabaseGuard::PGSQL_ONLY_REASON,
);

/**
 * Concurrent rejoin of one member must leave member_count equal to one active
 * row, not a lost-update double increment.
 */
it('REG-CH-007: concurrent rejoin keeps member_count aligned with the active roster', function (): void {
    // The product proof lives in the core package suite since the suites were relocated.
    $root = dirname(__DIR__, 2).'/packages/core';
    $process = new Process(
        [PHP_BINARY, 'vendor/bin/pest', 'tests/Feature/Evidence/PostgresMembershipTransitionRaceTest.php', '--filter=linearizes concurrent rejoin', '--no-coverage'],
        $root,
        array_merge($_ENV, $_SERVER, [
            'APP_ENV' => 'testing',
            'CHATOM_TEST_DESTRUCTIVE_OPT_IN' => '1',
        ]),
    );
    $process->setTimeout(120);
    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput().$process->getOutput());
})->skip(
    ! TestDatabaseGuard::isPostgresProfile(),
    TestDatabaseGuard::PGSQL_ONLY_REASON,
);
