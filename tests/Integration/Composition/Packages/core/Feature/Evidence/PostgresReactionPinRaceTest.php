<?php

declare(strict_types=1);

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

it('linearizes concurrent duplicate reaction add as one created and one unchanged', function (): void {
    assertReactionPinRace(
        scenario: 'reaction_add_add',
        expectReactionRows: 1,
        expectSummary: ['👍' => 1],
        expectCodes: ['created', 'unchanged'],
    );
})->skip(! TestDatabaseGuard::isPostgresProfile(), TestDatabaseGuard::PGSQL_ONLY_REASON);

it('linearizes concurrent remove and add on the same reaction key', function (): void {
    assertReactionPinRace(
        scenario: 'reaction_add_remove',
        expectReactionRows: 1,
        expectSummary: ['👍' => 1],
    );
})->skip(! TestDatabaseGuard::isPostgresProfile(), TestDatabaseGuard::PGSQL_ONLY_REASON);

it('linearizes concurrent duplicate pin as one created and one unchanged', function (): void {
    assertReactionPinRace(
        scenario: 'pin_pin',
        expectPinRows: 1,
        expectCodes: ['created', 'unchanged'],
    );
})->skip(! TestDatabaseGuard::isPostgresProfile(), TestDatabaseGuard::PGSQL_ONLY_REASON);

it('linearizes concurrent pin and unpin on the same message', function (): void {
    assertReactionPinRace(
        scenario: 'pin_unpin',
        expectPinRows: 1,
    );
})->skip(! TestDatabaseGuard::isPostgresProfile(), TestDatabaseGuard::PGSQL_ONLY_REASON);

/**
 * @param  array<string, int>|null  $expectSummary
 * @param  list<string>|null  $expectCodes
 */
function assertReactionPinRace(
    string $scenario,
    ?int $expectReactionRows = null,
    ?array $expectSummary = null,
    ?int $expectPinRows = null,
    ?array $expectCodes = null,
): void {
    $config = TestDatabaseGuard::connectionConfigFromEnvironment();
    TestDatabaseGuard::assertSafeForDestructiveWork($config);
    IsolatedSpaceDatabase::register('reaction_pin_race');
    $config = config('database.connections.reaction_pin_race');
    $space = (new Space)->id('default')->connection('reaction_pin_race');
    $space = spaceRegistryFixture(app(SpaceRegistry::class), $space)->get($space->getId());
    (new SchemaFixtures)->migrate($space);
    $lockKey = random_int(1, 2_000_000_000);
    $channelId = 'a56304e6-b54e-47f0-ba31-897fcb5d783a';
    $messageId = 'b56304e6-b54e-47f0-ba31-897fcb5d783a';
    $ownerId = 'c56304e6-b54e-47f0-ba31-897fcb5d783a';
    $actorId = 'd56304e6-b54e-47f0-ba31-897fcb5d783a';

    seedReactionPinRace(
        config: $config,
        channelId: $channelId,
        messageId: $messageId,
        ownerId: $ownerId,
        actorId: $actorId,
        scenario: $scenario,
    );

    $race = DB::connection('reaction_pin_race');
    $race->select('select pg_advisory_lock(?) as locked', [$lockKey]);

    try {
        $actors = [
            'A' => startReactionPinTransitionActor($config, $lockKey, 'A', $scenario, $channelId, $messageId, $ownerId, $actorId),
            'B' => startReactionPinTransitionActor($config, $lockKey, 'B', $scenario, $channelId, $messageId, $ownerId, $actorId),
        ];
        waitForReactionPinRaceGate($race, $actors);
        usleep(400_000);
        $race->select('select pg_advisory_unlock(?) as unlocked', [$lockKey]);

        $outcomes = [];

        foreach ($actors as $name => $process) {
            $process->wait();
            $outcomes[$name] = decodeReactionPinTransitionActor($process);
        }

        expect($outcomes['A']['status'])->toBe('ok')
            ->and($outcomes['B']['status'])->toBe('ok')
            ->and($outcomes['A']['backend_pid'])->not->toBe($outcomes['B']['backend_pid']);

        if ($expectCodes !== null) {
            expect([$outcomes['A']['code'], $outcomes['B']['code']])->toEqualCanonicalizing($expectCodes);
        }

        if ($expectReactionRows !== null) {
            $rows = (int) $race->table('chatom_reactions')->where('message_id', $messageId)->count();
            $summary = $race->table('chatom_messages')->where('id', $messageId)->value('reaction_summary');
            $decoded = is_string($summary) ? json_decode($summary, true) : $summary;

            expect($rows)->toBe($expectReactionRows)
                ->and($decoded)->toBe($expectSummary);
        }

        if ($expectPinRows !== null) {
            $pins = (int) $race->table('chatom_pins')
                ->where('channel_id', $channelId)
                ->where('message_id', $messageId)
                ->count();

            expect($pins)->toBe($expectPinRows);
        }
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
function seedReactionPinRace(
    array $config,
    string $channelId,
    string $messageId,
    string $ownerId,
    string $actorId,
    string $scenario,
): void {
    $race = DB::connection('reaction_pin_race');
    $now = now();
    $race->table('chatom_channels')->insert([
        'id' => $channelId,
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => $ownerId,
        'member_count' => 2,
        'next_message_position' => 1,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    foreach ([$ownerId, $actorId] as $userId) {
        $race->table('chatom_members')->insert([
            'id' => $userId === $ownerId ? 'e56304e6-b54e-47f0-ba31-897fcb5d783a' : 'f56304e6-b54e-47f0-ba31-897fcb5d783a',
            'channel_id' => $channelId,
            'actor_type' => 'user', 'actor_id' => $userId,
            'channel_role' => 'owner',
            'revision' => 1,
            'joined_at' => $now,
            'notifications' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    $race->table('chatom_messages')->insert([
        'id' => $messageId,
        'channel_id' => $channelId,
        'position' => 1,
        'position_source' => 'commit',
        'revision' => 1,
        'sender_type' => 'user', 'sender_id' => $ownerId,
        'type' => 'regular',
        'body' => 'race target',
        'status' => 'sent',
        'silent' => false,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    if ($scenario === 'reaction_add_remove') {
        $race->table('chatom_reactions')->insert([
            'id' => '0656304e-b54e-47f0-ba31-897fcb5d783a',
            'message_id' => $messageId,
            'actor_type' => 'user', 'actor_id' => $actorId,
            'emoji' => '👍',
            'created_at' => $now,
        ]);
        $race->table('chatom_messages')->where('id', $messageId)->update([
            'reaction_summary' => json_encode(['👍' => 1]),
        ]);
    }

    if ($scenario === 'pin_unpin') {
        $race->table('chatom_pins')->insert([
            'id' => '1656304e-b54e-47f0-ba31-897fcb5d783a',
            'channel_id' => $channelId,
            'message_id' => $messageId,
            'pinned_by_type' => 'user',
            'pinned_by_id' => $ownerId,
            'pinned_at' => $now,
        ]);
    }

    $race->statement('create table if not exists reaction_pin_race_gate (id integer primary key)');
}

/**
 * @param  array<string, mixed>  $config
 */
function startReactionPinTransitionActor(
    array $config,
    int $lockKey,
    string $role,
    string $scenario,
    string $channelId,
    string $messageId,
    string $ownerId,
    string $actorId,
): Process {
    $path = sys_get_temp_dir().'/chatom-reaction-pin-race-'.bin2hex(random_bytes(4)).'.json';
    file_put_contents($path, json_encode([
        'role' => $role,
        'scenario' => $scenario,
        'lock_key' => $lockKey,
        'channel_id' => $channelId,
        'message_id' => $messageId,
        'owner_id' => $ownerId,
        'actor_id' => $actorId,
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
        command: [PHP_BINARY, Workers::bin('reaction-pin-transition-actor.php'), $path],
        cwd: dirname(__DIR__, 7).'/packages/core',
        timeout: 25,
    );
    $process->start();

    return $process;
}

function waitForReactionPinRaceGate(Connection $race, array $actors): void
{
    $deadline = microtime(true) + 15;

    while (microtime(true) < $deadline) {
        if ($race->table('reaction_pin_race_gate')->count() >= 1) {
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

    throw new RuntimeException('reaction pin race gate was not signaled: '.json_encode($details, JSON_THROW_ON_ERROR));
}

function decodeReactionPinTransitionActor(Process $process): array
{
    return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
}
