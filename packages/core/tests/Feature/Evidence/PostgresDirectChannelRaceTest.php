<?php

declare(strict_types=1);

use Chatom\Schema\Internal\SpaceTablesBuilder;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Services\IsolatedSpaceDatabase;
use Chatom\Testkit\Internal\Services\ProcessWorker;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

afterEach(function (): void {
    IsolatedSpaceDatabase::tearDown();
});

it('converges on one direct channel after two concurrent inserts contend on its unique id', function (): void {
    $config = TestDatabaseGuard::connectionConfigFromEnvironment();
    TestDatabaseGuard::assertSafeForDestructiveWork($config);
    IsolatedSpaceDatabase::register('direct_race');
    $config = config('database.connections.direct_race');
    $space = (new Space)->id('default')->connection('direct_race');
    $space = spaceRegistryFixture(app(SpaceRegistry::class), $space)->get($space->getId());
    (new SpaceTablesBuilder)->createAll($space);

    $race = DB::connection('direct_race');
    $race->statement('create table direct_race_gate (id integer primary key)');
    $lockKey = random_int(1, 2_000_000_000);
    $actorA = 'a56304e6-b54e-47f0-ba31-897fcb5d783a';
    $actorB = 'b56304e6-b54e-47f0-ba31-897fcb5d783a';
    $race->select('select pg_advisory_lock(?)', [$lockKey]);
    $race->beginTransaction();
    $race->statement('lock table chatom_channels in share mode');

    $actors = [
        'A' => startDirectChannelRaceActor($config, 'A', $lockKey, $actorA, $actorB),
        'B' => startDirectChannelRaceActor($config, 'B', $lockKey, $actorA, $actorB),
    ];

    try {
        waitForDirectRace($race, $actors, static fn (): bool => $race->table('direct_race_gate')->count() === 2);
        $race->select('select pg_advisory_unlock(?)', [$lockKey]);

        // Both actors pass the absent-row reads, then their inserts block on the
        // parent's SHARE table lock. Releasing it creates a real unique-key race.
        waitForDirectRace($race, $actors, static function () use ($race): bool {
            return (int) $race->selectOne("select count(distinct activity.pid) as total from pg_stat_activity activity join pg_locks lock on lock.pid = activity.pid where activity.application_name like 'chatom_direct_%' and lock.granted = false and lock.relation = 'chatom_channels'::regclass")->total === 2;
        });
        $race->commit();

        $outcomes = [];
        foreach ($actors as $name => $process) {
            $process->wait();
            $outcomes[$name] = json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR);
        }

        expect($outcomes['A']['status'])->toBe('ok')
            ->and($outcomes['B']['status'])->toBe('ok')
            ->and($outcomes['A']['backend_pid'])->not->toBe($outcomes['B']['backend_pid'])
            ->and($outcomes['A']['channel_id'])->toBe($outcomes['B']['channel_id'])
            ->and($race->table('chatom_channels')->count())->toBe(1)
            ->and($race->table('chatom_members')->count())->toBe(2);
    } finally {
        if ($race->transactionLevel() > 0) {
            $race->rollBack();
        }
        $race->select('select pg_advisory_unlock(?)', [$lockKey]);
    }
})->skip(! TestDatabaseGuard::isPostgresProfile(), TestDatabaseGuard::PGSQL_ONLY_REASON);

/** @param array<string, mixed> $config */
function startDirectChannelRaceActor(array $config, string $role, int $lockKey, string $actorA, string $actorB): Process
{
    $path = tempnam(sys_get_temp_dir(), 'chatom-direct-race-');

    if ($path === false) {
        throw new RuntimeException('Could not create a direct-race actor payload.');
    }
    file_put_contents($path, json_encode([
        'connection' => $config,
        'role' => $role,
        'lock_key' => $lockKey,
        'actor_a' => $actorA,
        'actor_b' => $actorB,
    ], JSON_THROW_ON_ERROR));

    $process = new Process(
        command: [PHP_BINARY, ProcessWorker::bin('direct-channel-actor.php'), $path],
        cwd: dirname(__DIR__, 3),
        timeout: 25,
    );
    $process->start();

    return $process;
}

/** @param array<string, Process> $actors */
function waitForDirectRace(Connection $race, array $actors, Closure $condition): void
{
    $deadline = microtime(true) + 12;

    while (microtime(true) < $deadline) {
        if ($condition()) {
            return;
        }

        usleep(20_000);
    }

    $details = [];
    foreach ($actors as $name => $process) {
        $details[$name] = [
            'running' => $process->isRunning(),
            'exit' => $process->getExitCode(),
            'stdout' => $process->getOutput(),
            'stderr' => $process->getErrorOutput(),
        ];
    }

    $details['activity'] = $race->select('select application_name, state, wait_event_type, wait_event, query from pg_stat_activity where datname = current_database() and pid <> pg_backend_pid()');

    throw new RuntimeException('direct race gate not reached: '.json_encode($details, JSON_THROW_ON_ERROR));
}
