<?php

declare(strict_types=1);

use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Services\IsolatedSpaceDatabase;
use Chatom\Testkit\Internal\Services\MessageRaceHoldStage;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Chatom\Testkit\SchemaFixtures;
use Chatom\Tests\Support\Composition\Workers;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

afterEach(function (): void {
    IsolatedSpaceDatabase::tearDown();
});

it('rejects a concurrent edit at the same expected revision', function (): void {
    $config = TestDatabaseGuard::connectionConfigFromEnvironment();
    TestDatabaseGuard::assertSafeForDestructiveWork($config);
    IsolatedSpaceDatabase::register('message_revision_race');
    $config = config('database.connections.message_revision_race');
    $lockKey = random_int(1, 2_000_000_000);
    $channelId = 'e56304e6-b54e-47f0-ba31-897fcb5d783a';
    $messageId = 'f56304e6-b54e-47f0-ba31-897fcb5d783a';
    $senderId = 'd56304e6-b54e-47f0-ba31-897fcb5d783a';

    $space = (new Space)->id('default')->connection('message_revision_race');
    $space = spaceRegistryFixture(app(SpaceRegistry::class), $space)->get($space->getId());
    (new SchemaFixtures)->migrate($space);
    Schema::connection('message_revision_race')->create('message_race_gate', function (Blueprint $table): void {
        $table->integer('id')->primary();
    });

    $race = DB::connection('message_revision_race');
    $now = now();
    $race->table('chatom_channels')->insert([
        'id' => $channelId,
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => $senderId,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $race->table('chatom_members')->insert([
        'id' => 'a56304e6-b54e-47f0-ba31-897fcb5d783a',
        'channel_id' => $channelId,
        'actor_type' => 'user', 'actor_id' => $senderId,
        'channel_role' => 'member',
        'revision' => 1,
        'joined_at' => $now,
        'notifications' => true,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $race->table('chatom_messages')->insert([
        'id' => $messageId,
        'channel_id' => $channelId,
        'position' => 1,
        'position_source' => 'commit',
        'revision' => 1,
        'sender_type' => 'user', 'sender_id' => $senderId,
        'type' => 'regular',
        'body' => 'seed',
        'status' => 'sent',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $race->select('select pg_advisory_lock(?) as locked', [$lockKey]);

    try {
        $actors = [
            'A' => startMessageEditRaceActor($config, $lockKey, 'A', $channelId, $messageId),
            'B' => startMessageEditRaceActor($config, $lockKey, 'B', $channelId, $messageId),
        ];
        MessageRaceHoldStage::waitForGate(MessageRaceHoldStage::pdo($config));
        usleep(400_000);
        $race->select('select pg_advisory_unlock(?) as unlocked', [$lockKey]);

        $outcomes = [];

        foreach ($actors as $name => $process) {
            $process->wait();
            $outcomes[$name] = decodeMessageEditRaceActor($process);
        }

        $codes = [$outcomes['A']['code'], $outcomes['B']['code']];

        expect($outcomes['A']['status'])->toBe('ok')
            ->and($outcomes['B']['status'])->toBe('ok')
            ->and($codes)->toEqualCanonicalizing(['created', 'stale_revision'])
            ->and((int) $race->table('chatom_messages')->where('id', $messageId)->value('revision'))->toBe(2);
    } finally {
        try {
            $race->select('select pg_advisory_unlock(?) as unlocked', [$lockKey]);
        } catch (Throwable) {
        }
    }
})->skip(! TestDatabaseGuard::isPostgresProfile(), TestDatabaseGuard::PGSQL_ONLY_REASON);

/**
 * @param  array<string, mixed>  $config
 */
function startMessageEditRaceActor(
    array $config,
    int $lockKey,
    string $role,
    string $channelId,
    string $messageId,
): Process {
    $path = sys_get_temp_dir().'/chatom-message-edit-'.$role.'-'.bin2hex(random_bytes(4)).'.json';
    file_put_contents($path, json_encode([
        'role' => $role,
        'lock_key' => $lockKey,
        'channel_id' => $channelId,
        'message_id' => $messageId,
        'expected_revision' => 1,
        'connection' => $config,
    ], JSON_THROW_ON_ERROR));

    $process = new Process(
        command: [PHP_BINARY, Workers::bin('message-edit-race-actor.php'), $path],
        cwd: dirname(__DIR__, 7).'/packages/core',
        timeout: 30,
    );
    $process->start();

    return $process;
}

/**
 * @return array<string, mixed>
 */
function decodeMessageEditRaceActor(Process $process): array
{
    $output = trim($process->getOutput());
    $line = trim((string) (array_slice(preg_split("/\r\n|\n|\r/", $output) ?: [], -1)[0] ?? ''));
    $decoded = json_decode($line, true);

    if (! is_array($decoded)) {
        throw new RuntimeException($output."\n".$process->getErrorOutput());
    }

    return $decoded;
}
