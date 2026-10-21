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

it('linearizes concurrent duplicate mark as one created and one unchanged', function (): void {
    assertReadWatermarkRace(
        scenario: 'mark_mark',
        expectPosition: 2,
        expectCodes: ['created', 'unchanged'],
    );
})->skip(! TestDatabaseGuard::isPostgresProfile(), TestDatabaseGuard::PGSQL_ONLY_REASON);

it('keeps the greater watermark when low and high marks race', function (): void {
    assertReadWatermarkRace(
        scenario: 'high_low',
        expectPosition: 2,
    );
})->skip(! TestDatabaseGuard::isPostgresProfile(), TestDatabaseGuard::PGSQL_ONLY_REASON);

/**
 * @param  list<string>|null  $expectCodes
 */
function assertReadWatermarkRace(
    string $scenario,
    int $expectPosition,
    ?array $expectCodes = null,
): void {
    $config = TestDatabaseGuard::connectionConfigFromEnvironment();
    TestDatabaseGuard::assertSafeForDestructiveWork($config);
    IsolatedSpaceDatabase::register('read_watermark_race');
    $config = config('database.connections.read_watermark_race');
    $space = (new Space)->id('default')->connection('read_watermark_race');
    $space = spaceRegistryFixture(app(SpaceRegistry::class), $space)->get($space->getId());
    (new SchemaFixtures)->migrate($space);
    $lockKey = random_int(1, 2_000_000_000);
    $channelId = 'a56304e6-b54e-47f0-ba31-897fcb5d783a';
    $messageLow = 'b56304e6-b54e-47f0-ba31-897fcb5d783a';
    $messageHigh = 'c56304e6-b54e-47f0-ba31-897fcb5d783a';
    $readerId = 'd56304e6-b54e-47f0-ba31-897fcb5d783a';
    $ownerId = 'e56304e6-b54e-47f0-ba31-897fcb5d783a';

    seedReadWatermarkRace(
        config: $config,
        channelId: $channelId,
        messageLow: $messageLow,
        messageHigh: $messageHigh,
        readerId: $readerId,
        ownerId: $ownerId,
    );

    $race = DB::connection('read_watermark_race');
    $race->select('select pg_advisory_lock(?) as locked', [$lockKey]);

    try {
        $payload = [
            'scenario' => $scenario,
            'lock_key' => $lockKey,
            'channel_id' => $channelId,
            'reader_id' => $readerId,
            'message_id' => $messageHigh,
            'high_message_id' => $messageHigh,
            'low_message_id' => $messageLow,
            'connection' => [
                'driver' => 'pgsql',
                'host' => $config['host'],
                'port' => $config['port'],
                'database' => $config['database'],
                'username' => $config['username'],
                'password' => $config['password'],
                'search_path' => $config['search_path'] ?? null,
            ],
        ];

        $actors = [
            'A' => startReadWatermarkRaceActor($payload, 'A'),
            'B' => startReadWatermarkRaceActor($payload, 'B'),
        ];
        waitForReadWatermarkRaceGate($race, $actors);
        usleep(400_000);
        $race->select('select pg_advisory_unlock(?) as unlocked', [$lockKey]);

        $outcomes = [];

        foreach ($actors as $name => $process) {
            $process->wait();
            $outcomes[$name] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        }

        expect($outcomes['A']['status'])->toBe('ok')
            ->and($outcomes['B']['status'])->toBe('ok')
            ->and($outcomes['A']['backend_pid'])->not->toBe($outcomes['B']['backend_pid']);

        if ($expectCodes !== null) {
            expect([$outcomes['A']['code'], $outcomes['B']['code']])->toEqualCanonicalizing($expectCodes);
        }

        $position = (int) $race->table('chatom_members')
            ->where('channel_id', $channelId)
            ->where('actor_id', $readerId)
            ->value('last_read_position');

        expect($position)->toBe($expectPosition);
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
function seedReadWatermarkRace(
    array $config,
    string $channelId,
    string $messageLow,
    string $messageHigh,
    string $readerId,
    string $ownerId,
): void {
    $race = DB::connection('read_watermark_race');
    $now = now();
    $race->table('chatom_channels')->insert([
        'id' => $channelId,
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => $ownerId,
        'member_count' => 2,
        'next_message_position' => 2,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    foreach ([$ownerId, $readerId] as $index => $userId) {
        $race->table('chatom_members')->insert([
            'id' => $index === 0 ? 'f56304e6-b54e-47f0-ba31-897fcb5d783a' : '0656304e-b54e-47f0-ba31-897fcb5d783a',
            'channel_id' => $channelId,
            'actor_type' => 'user', 'actor_id' => $userId,
            'channel_role' => 'member',
            'revision' => 1,
            'joined_at' => $now,
            'notifications' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    foreach ([[$messageLow, 1], [$messageHigh, 2]] as [$messageId, $position]) {
        $race->table('chatom_messages')->insert([
            'id' => $messageId,
            'channel_id' => $channelId,
            'position' => $position,
            'position_source' => 'commit',
            'revision' => 1,
            'sender_type' => 'user', 'sender_id' => $ownerId,
            'type' => 'regular',
            'body' => "msg-{$position}",
            'status' => 'sent',
            'silent' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    $race->statement('create table if not exists read_watermark_race_gate (id integer primary key)');
}

/**
 * @param  array<string, mixed>  $payload
 */
function startReadWatermarkRaceActor(array $payload, string $role): Process
{
    $path = sys_get_temp_dir().'/chatom-read-watermark-race-'.bin2hex(random_bytes(4)).'.json';
    $payload['role'] = $role;
    file_put_contents($path, json_encode($payload, JSON_THROW_ON_ERROR));

    $process = new Process(
        command: [PHP_BINARY, Workers::bin('read-watermark-race-actor.php'), $path],
        cwd: dirname(__DIR__, 7).'/packages/core',
        timeout: 25,
    );
    $process->start();

    return $process;
}

function waitForReadWatermarkRaceGate(Connection $race, array $actors): void
{
    $deadline = microtime(true) + 15;

    while (microtime(true) < $deadline) {
        if ($race->table('read_watermark_race_gate')->count() >= 1) {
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

    throw new RuntimeException('read watermark race gate was not signaled: '.json_encode($details, JSON_THROW_ON_ERROR));
}
