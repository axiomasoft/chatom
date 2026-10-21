<?php

declare(strict_types=1);

use Chatom\Members\Enums\MemberRole;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Services\IsolatedSpaceDatabase;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Chatom\Testkit\SchemaFixtures;
use Chatom\Tests\Support\Composition\Workers;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

afterEach(function (): void {
    IsolatedSpaceDatabase::tearDown();
});

it('linearizes concurrent rejoin so member_count matches the active roster', function (): void {
    assertMembershipRace(
        scenario: 'remove_rejoin',
        expectActive: 2,
        expectCount: 2,
    );
})->skip(! TestDatabaseGuard::isPostgresProfile(), TestDatabaseGuard::PGSQL_ONLY_REASON);

it('linearizes concurrent duplicate add as one created and one unchanged', function (): void {
    assertMembershipRace(
        scenario: 'add_add',
        expectActive: 2,
        expectCount: 2,
        expectCodes: ['created', 'unchanged'],
    );
})->skip(! TestDatabaseGuard::isPostgresProfile(), TestDatabaseGuard::PGSQL_ONLY_REASON);

it('linearizes add after remove as a single active rejoin seat', function (): void {
    assertMembershipRace(
        scenario: 'add_remove',
        expectActive: 2,
        expectCount: 2,
    );
})->skip(! TestDatabaseGuard::isPostgresProfile(), TestDatabaseGuard::PGSQL_ONLY_REASON);

it('rejects role change on a seat removed under lock ordering', function (): void {
    assertMembershipRace(
        scenario: 'role_remove',
        expectActive: 1,
        expectCount: 1,
        expectCodes: ['created', 'unauthorized'],
    );
})->skip(! TestDatabaseGuard::isPostgresProfile(), TestDatabaseGuard::PGSQL_ONLY_REASON);

it('rejects removing the last owner under concurrency', function (): void {
    assertMembershipRace(
        scenario: 'last_owner',
        expectActive: 1,
        expectCount: 1,
        expectCodes: ['created', 'invalid_intent'],
    );
})->skip(! TestDatabaseGuard::isPostgresProfile(), TestDatabaseGuard::PGSQL_ONLY_REASON);

/**
 * @param  list<string>|null  $expectCodes
 */
function assertMembershipRace(
    string $scenario,
    int $expectActive,
    int $expectCount,
    ?array $expectCodes = null,
): void {
    $config = TestDatabaseGuard::connectionConfigFromEnvironment();
    TestDatabaseGuard::assertSafeForDestructiveWork($config);
    IsolatedSpaceDatabase::register('membership_race');
    $config = config('database.connections.membership_race');
    $space = (new Space)->id('default')->connection('membership_race');
    $space = spaceRegistryFixture(app(SpaceRegistry::class), $space)->get($space->getId());
    (new SchemaFixtures)->migrate($space);
    $lockKey = random_int(1, 2_000_000_000);
    $channelId = 'f46304e6-b54e-47f0-ba31-897fcb5d783a';
    $ownerId = 'a46304e6-b54e-47f0-ba31-897fcb5d783a';
    $targetId = 'b46304e6-b54e-47f0-ba31-897fcb5d783a';

    seedMembershipRace(
        config: $config,
        channelId: $channelId,
        ownerId: $ownerId,
        targetId: $targetId,
        scenario: $scenario,
    );

    $race = DB::connection('membership_race');
    $race->select('select pg_advisory_lock(?) as locked', [$lockKey]);

    try {
        $actors = [
            'A' => startMembershipTransitionActor($config, $lockKey, 'A', $scenario, $channelId, $ownerId, $targetId),
            'B' => startMembershipTransitionActor($config, $lockKey, 'B', $scenario, $channelId, $ownerId, $targetId),
        ];
        waitForMembershipRaceGate($race, $actors);
        usleep(400_000);
        $race->select('select pg_advisory_unlock(?) as unlocked', [$lockKey]);

        $outcomes = [];

        foreach ($actors as $name => $process) {
            $process->wait();
            $outcomes[$name] = decodeMembershipTransitionActor($process);
        }

        expect($outcomes['A']['status'])->toBe('ok')
            ->and($outcomes['B']['status'])->toBe('ok')
            ->and($outcomes['A']['backend_pid'])->not->toBe($outcomes['B']['backend_pid']);

        if ($expectCodes !== null) {
            expect([$outcomes['A']['code'], $outcomes['B']['code']])->toEqualCanonicalizing($expectCodes);
        }

        $active = (int) $race->table('chatom_members')->whereNull('left_at')->count();
        $count = (int) $race->table('chatom_channels')->where('id', $channelId)->value('member_count');

        if ($active !== $expectActive || $count !== $expectCount) {
            throw new RuntimeException(json_encode([
                'outcomes' => $outcomes,
                'members' => $race->table('chatom_members')->get(['actor_id', 'channel_role', 'left_at'])->all(),
                'member_count' => $count,
            ], JSON_THROW_ON_ERROR));
        }

        expect($active)->toBe($expectActive)
            ->and($count)->toBe($expectCount)
            ->and($count)->toBe($active);
    } finally {
        try {
            $race->select('select pg_advisory_unlock(?) as unlocked', [$lockKey]);
        } catch (Throwable) {
        }
    }
}

/**
 * @param  array<string, mixed>  $config
 */
function seedMembershipRace(
    array $config,
    string $channelId,
    string $ownerId,
    string $targetId,
    string $scenario,
): void {
    $race = DB::connection('membership_race');
    $now = now();
    $race->table('chatom_channels')->insert([
        'id' => $channelId,
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => $ownerId,
        'member_count' => 1,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $race->table('chatom_members')->insert([
        'id' => 'c46304e6-b54e-47f0-ba31-897fcb5d783a',
        'channel_id' => $channelId,
        'actor_type' => 'user', 'actor_id' => $ownerId,
        'channel_role' => MemberRole::Owner->value,
        'revision' => 1,
        'joined_at' => $now,
        'notifications' => true,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    if (in_array($scenario, ['remove_rejoin', 'add_remove', 'role_remove', 'last_owner'], true)) {
        $race->table('chatom_members')->insert([
            'id' => 'd46304e6-b54e-47f0-ba31-897fcb5d783a',
            'channel_id' => $channelId,
            'actor_type' => 'user', 'actor_id' => $targetId,
            'channel_role' => $scenario === 'last_owner' ? MemberRole::Owner->value : MemberRole::Member->value,
            'revision' => 1,
            'joined_at' => $now,
            'left_at' => $scenario === 'remove_rejoin' ? $now : null,
            'notifications' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if ($scenario === 'remove_rejoin') {
            $race->table('chatom_channels')->where('id', $channelId)->update(['member_count' => 1]);
        }

        if (in_array($scenario, ['add_remove', 'role_remove', 'last_owner'], true)) {
            $race->table('chatom_channels')->where('id', $channelId)->update(['member_count' => 2]);
        }
    }

    $race->statement('create table if not exists membership_race_gate (id integer primary key)');
    $race->statement(<<<'SQL'
        create table if not exists chatom_audit_records (
            id uuid primary key,
            action varchar(255) not null,
            actor_type varchar(255) not null,
            actor_id varchar(255) not null,
            target json not null,
            outcome varchar(255) not null,
            correlation_id varchar(255) null,
            occurred_at timestamp not null
        )
        SQL);
}

/**
 * @param  array<string, mixed>  $config
 */
function startMembershipTransitionActor(
    array $config,
    int $lockKey,
    string $role,
    string $scenario,
    string $channelId,
    string $ownerId,
    string $targetId,
): Process {
    $path = sys_get_temp_dir().'/chatom-membership-race-'.bin2hex(random_bytes(4)).'.json';
    file_put_contents($path, json_encode([
        'role' => $role,
        'scenario' => $scenario,
        'lock_key' => $lockKey,
        'channel_id' => $channelId,
        'owner_id' => $ownerId,
        'target_id' => $targetId,
        'connection' => [
            'driver' => 'pgsql',
            'host' => $config['host'],
            'port' => $config['port'],
            'database' => $config['database'],
            'username' => $config['username'],
            'password' => $config['password'],
            'search_path' => $config['search_path'] ?? null,
        ],
    ], JSON_THROW_ON_ERROR));

    $process = new Process(
        command: [PHP_BINARY, Workers::bin('membership-transition-actor.php'), $path],
        cwd: dirname(__DIR__, 7).'/packages/core',
        timeout: 25,
    );
    $process->start();

    return $process;
}

function waitForMembershipRaceGate(Connection $race, array $actors): void
{
    $deadline = microtime(true) + 15;

    while (microtime(true) < $deadline) {
        if ($race->table('membership_race_gate')->count() >= 1) {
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

    throw new RuntimeException('membership race gate was not signaled: '.json_encode($details, JSON_THROW_ON_ERROR));
}

function decodeMembershipTransitionActor(Process $process): array
{
    $output = trim($process->getOutput());
    $line = str_contains($output, "\n") ? trim(substr($output, strrpos($output, "\n") + 1)) : $output;

    return json_decode($line, true, flags: JSON_THROW_ON_ERROR);
}
