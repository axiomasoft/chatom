<?php

declare(strict_types=1);

use Chatom\Configuration\Data\StorageSettings;
use Chatom\Messages\Internal\Services\MessageService;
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

it('orders concurrent sends by commit position even when the later-started id commits first', function (): void {
    $config = TestDatabaseGuard::connectionConfigFromEnvironment();
    TestDatabaseGuard::assertSafeForDestructiveWork($config);
    IsolatedSpaceDatabase::register('message_order_race');
    $config = config('database.connections.message_order_race');
    $lockKey = random_int(1, 2_000_000_000);
    $channelId = 'a56304e6-b54e-47f0-ba31-897fcb5d783a';
    $senderId = 'b56304e6-b54e-47f0-ba31-897fcb5d783a';

    $space = (new Space)->id('default')->connection('message_order_race');
    $space = spaceRegistryFixture(app(SpaceRegistry::class), $space)->get($space->getId());
    (new SchemaFixtures)->migrate($space);
    Schema::connection('message_order_race')->create('message_race_gate', function (Blueprint $table): void {
        $table->integer('id')->primary();
    });

    config()->set('database.default', 'message_order_race');
    DB::purge('message_order_race');
    $race = DB::connection('message_order_race');
    $now = now();
    $race->table('chatom_channels')->insert([
        'id' => $channelId,
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => $senderId,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $race->table('chatom_members')->insert([
        'id' => 'c56304e6-b54e-47f0-ba31-897fcb5d783a',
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
            'A' => startMessageOrderSendActor($config, $lockKey, 'A', $channelId, $senderId),
            'B' => startMessageOrderSendActor($config, $lockKey, 'B', $channelId, $senderId),
        ];
        MessageRaceHoldStage::waitForGate(MessageRaceHoldStage::pdo($config));
        usleep(400_000);
        $race->select('select pg_advisory_unlock(?) as unlocked', [$lockKey]);

        $outcomes = [];

        foreach ($actors as $name => $process) {
            $process->wait();
            $outcomes[$name] = decodeMessageOrderSendActor($process);
        }

        expect($outcomes['A']['status'])->toBe('ok')
            ->and($outcomes['B']['status'])->toBe('ok')
            ->and($race->table('chatom_messages')->count())->toBe(2)
            ->and($outcomes['A']['position'])->toBe(1)
            ->and($outcomes['B']['position'])->toBe(2);

        config()->set('database.default', 'message_order_race');
        $history = app(MessageService::class)->history(
            channel: new (app(StorageSettings::class)->model('channel'))(['id' => $channelId]),
        );
        $ids = $history->getCollection()->pluck('id')->values()->all();

        expect($ids[0])->toBe($outcomes['B']['message_id'])
            ->and($ids[1])->toBe($outcomes['A']['message_id']);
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
function startMessageOrderSendActor(array $config, int $lockKey, string $role, string $channelId, string $senderId): Process
{
    $path = sys_get_temp_dir().'/chatom-message-order-'.$role.'-'.bin2hex(random_bytes(4)).'.json';
    file_put_contents($path, json_encode([
        'role' => $role,
        'lock_key' => $lockKey,
        'channel_id' => $channelId,
        'sender_id' => $senderId,
        'connection' => $config,
    ], JSON_THROW_ON_ERROR));

    $process = new Process(
        command: [PHP_BINARY, Workers::bin('message-order-send-actor.php'), $path],
        cwd: dirname(__DIR__, 7).'/packages/core',
        timeout: 30,
    );
    $process->start();

    return $process;
}

/**
 * @return array<string, mixed>
 */
function decodeMessageOrderSendActor(Process $process): array
{
    $output = trim($process->getOutput());
    $line = trim((string) (array_slice(preg_split("/\r\n|\n|\r/", $output) ?: [], -1)[0] ?? ''));
    $decoded = json_decode($line, true);

    if (! is_array($decoded)) {
        throw new RuntimeException($output."\n".$process->getErrorOutput());
    }

    return $decoded;
}
