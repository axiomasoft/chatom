<?php

declare(strict_types=1);

use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Services\IsolatedSpaceDatabase;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Chatom\Testkit\SchemaFixtures;
use Chatom\Tests\Support\Composition\Workers;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

it('gives one session the message and the other a replay without a second intent', function (): void {
    $config = TestDatabaseGuard::connectionConfigFromEnvironment();
    TestDatabaseGuard::assertSafeForDestructiveWork($config);
    IsolatedSpaceDatabase::register('message_race');
    $config = config('database.connections.message_race');
    $lockKey = random_int(1, 2_000_000_000);
    $channelId = 'c36304e6-b54e-47f0-ba31-897fcb5d783a';
    $senderId = 'd36304e6-b54e-47f0-ba31-897fcb5d783a';

    $space = (new Space)->id('default')->connection('message_race');
    $space = spaceRegistryFixture(app(SpaceRegistry::class), $space)->get($space->getId());
    (new SchemaFixtures)->migrate($space);
    Schema::connection('message_race')->create('message_race_gate', function (Blueprint $table): void {
        $table->integer('id')->primary();
    });

    config()->set('database.default', 'message_race');
    DB::purge('message_race');
    $race = DB::connection('message_race');
    $now = now();
    $race->table('chatom_channels')->insert([
        'id' => $channelId,
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => $senderId,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $race->table('chatom_members')->insert([
        'id' => 'e36304e6-b54e-47f0-ba31-897fcb5d783a',
        'channel_id' => $channelId,
        'actor_type' => 'user', 'actor_id' => $senderId,
        'channel_role' => 'member',
        'joined_at' => $now,
        'notifications' => true,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $race->select('select pg_advisory_lock(?) as locked', [$lockKey]);

    try {
        $actors = [
            'A' => startMessageSendActor($config, $lockKey, 'A', $channelId, $senderId),
            'B' => startMessageSendActor($config, $lockKey, 'B', $channelId, $senderId),
        ];
        waitForMessageIdempotencyRaceGate($race, $actors);
        usleep(400_000);
        $race->select('select pg_advisory_unlock(?) as unlocked', [$lockKey]);

        $outcomes = [];

        foreach ($actors as $name => $process) {
            $process->wait();
            $outcomes[$name] = decodeMessageSendActor($process);
        }

        $encoded = json_encode($outcomes, JSON_THROW_ON_ERROR);

        expect($encoded)->not->toContain('25P02')
            ->and($outcomes['A']['backend_pid'])->not->toBe($outcomes['B']['backend_pid'])
            ->and($outcomes['A']['status'])->toBe('ok')
            ->and($race->table('chatom_messages')->count())->toBe(1)
            ->and($race->table('chatom_outbox')->count())->toBe(1)
            ->and($race->table('chatom_receipts')->count())->toBe(1)
            ->and($race->table('chatom_receipts')->value('state'))->toBe('committed');

        $loser = $outcomes['B']['status'];
        expect(in_array($loser, ['ok', 'retry'], true))->toBeTrue();

        if ($loser === 'ok') {
            expect($outcomes['B']['message_id'])->toBe($outcomes['A']['message_id']);
        } else {
            expect($outcomes['B']['sqlstate'])->toBeIn(['40001', '40P01', '55P03']);
        }
    } finally {
        try {
            $race->select('select pg_advisory_unlock(?) as unlocked', [$lockKey]);
        } catch (Throwable) {
        }
    }
})->skip(
    ! TestDatabaseGuard::isPostgresProfile(),
    TestDatabaseGuard::PGSQL_ONLY_REASON,
);

afterEach(function (): void {
    IsolatedSpaceDatabase::tearDown();
});

/**
 * @param  array<string, mixed>  $config
 */
function startMessageSendActor(array $config, int $lockKey, string $role, string $channelId, string $senderId): Process
{
    $path = sys_get_temp_dir().'/chatom-message-race-'.$role.'-'.bin2hex(random_bytes(4)).'.json';
    file_put_contents($path, json_encode([
        'role' => $role,
        'lock_key' => $lockKey,
        'channel_id' => $channelId,
        'sender_id' => $senderId,
        'connection' => $config,
    ], JSON_THROW_ON_ERROR));

    $process = new Process(
        command: [PHP_BINARY, Workers::bin('message-send-actor.php'), $path],
        cwd: dirname(__DIR__, 7).'/packages/core',
        timeout: 30,
    );
    $process->start();

    return $process;
}

/**
 * @param  array<string, Process>  $actors
 */
function waitForMessageIdempotencyRaceGate(Connection $race, array $actors): void
{
    $deadline = microtime(true) + 15;

    while (microtime(true) < $deadline) {
        if ($race->table('message_race_gate')->count() > 0) {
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

    throw new RuntimeException('Message race gate was not reached. '.json_encode($details, JSON_THROW_ON_ERROR));
}

/**
 * @return array<string, mixed>
 */
function decodeMessageSendActor(Process $process): array
{
    $output = trim($process->getOutput());
    $line = trim((string) (array_slice(preg_split("/\r\n|\n|\r/", $output) ?: [], -1)[0] ?? ''));
    $decoded = json_decode($line, true);

    if (! is_array($decoded)) {
        throw new RuntimeException($output."\n".$process->getErrorOutput());
    }

    return $decoded;
}
