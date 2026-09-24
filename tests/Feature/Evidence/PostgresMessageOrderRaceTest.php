<?php

declare(strict_types=1);

use Chatom\Models\Channels\Channel;
use Chatom\Panels\Panel;
use Chatom\Panels\PanelRegistry;
use Chatom\Schema\ChatomSchema;
use Chatom\Schema\PanelTablesBuilder;
use Chatom\Services\Messages\MessageService;
use Chatom\Tests\Support\Concurrency\MessageRaceHoldPipe;
use Chatom\Tests\Support\Database\IsolatedPanelDatabase;
use Chatom\Tests\Support\Database\TestDatabaseGuard;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

afterEach(function (): void {
    IsolatedPanelDatabase::tearDown();
});

it('orders concurrent sends by commit position even when the later-started id commits first', function (): void {
    $config = TestDatabaseGuard::connectionConfigFromEnvironment();
    TestDatabaseGuard::assertSafeForDestructiveWork($config);
    IsolatedPanelDatabase::register('message_order_race');
    $config = config('database.connections.message_order_race');
    $lockKey = random_int(1, 2_000_000_000);
    $channelId = 'a56304e6-b54e-47f0-ba31-897fcb5d783a';
    $senderId = 'b56304e6-b54e-47f0-ba31-897fcb5d783a';

    $panel = (new Panel)->id('default')->connection('message_order_race');
    (new PanelTablesBuilder)->createAll($panel);
    app(PanelRegistry::class)->register($panel);
    Schema::connection('message_order_race')->create((string) config('chatom.table_names.outbox'), function (Blueprint $table): void {
        ChatomSchema::key(table: $table);
        $table->string('event_id')->unique();
        ChatomSchema::panel(table: $table);
        $table->string('topic')->nullable();
        $table->string('event');
        $table->json('payload');
        $table->timestamp('available_at');
        $table->timestamp('dispatched_at')->nullable();
        $table->unsignedInteger('attempts')->default(0);
        $table->string('status')->default('pending');
        $table->timestamps();
        $table->index(['status', 'available_at']);
    });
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
        'created_by' => $senderId,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $race->table('chatom_members')->insert([
        'id' => 'c56304e6-b54e-47f0-ba31-897fcb5d783a',
        'channel_id' => $channelId,
        'user_id' => $senderId,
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
        MessageRaceHoldPipe::waitForGate(MessageRaceHoldPipe::pdo($config));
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
            channel: new Channel(['id' => $channelId]),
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
})->skip(! TestDatabaseGuard::isPostgresProfile(), TestDatabaseGuard::SQLITE_SKIP_REASON);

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
        command: [PHP_BINARY, dirname(__DIR__, 2).'/Support/Concurrency/bin/message-order-send-actor.php', $path],
        cwd: dirname(__DIR__, 3),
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
