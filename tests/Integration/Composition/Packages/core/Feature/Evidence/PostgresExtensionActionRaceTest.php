<?php

declare(strict_types=1);

use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Internal\Data\EditMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Actors\TestActor;
use Chatom\Testkit\Internal\Services\CounterExtension;
use Chatom\Testkit\Internal\Services\CounterExtensionFixture;
use Chatom\Testkit\Internal\Services\IsolatedSpaceDatabase;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Chatom\Testkit\SchemaFixtures;
use Chatom\Tests\Support\Composition\Workers;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

it('gives one session the extension transition and the other a replay', function (): void {
    [$race, $config, $lockKey, $channelId, $senderId, $messageId] = seedExtensionRace();

    $race->select('select pg_advisory_lock(?) as locked', [$lockKey]);

    try {
        $actors = [
            'A' => startExtensionActionActor($config, $lockKey, 'A', $messageId, $senderId),
            'B' => startExtensionActionActor($config, $lockKey, 'B', $messageId, $senderId),
        ];
        waitForExtensionRaceGate($race, $actors);
        usleep(400_000);
        $race->select('select pg_advisory_unlock(?) as unlocked', [$lockKey]);

        $outcomes = [];

        foreach ($actors as $name => $process) {
            $process->wait();
            $outcomes[$name] = decodeExtensionActionActor($process);
        }

        $encoded = json_encode($outcomes, JSON_THROW_ON_ERROR);
        $stored = extensionRaceCount($race);

        expect($encoded)->not->toContain('25P02')
            ->and($outcomes['A']['backend_pid'])->not->toBe($outcomes['B']['backend_pid'])
            ->and($outcomes['A']['status'])->toBe('ok')
            ->and($outcomes['A']['count'])->toBe(1)
            ->and($stored)->toBe(1)
            ->and($race->table('chatom_receipts')->count())->toBe(1)
            ->and($race->table('chatom_receipts')->value('state'))->toBe('committed');

        $loser = $outcomes['B']['status'];
        expect(in_array($loser, ['ok', 'retry'], true))->toBeTrue();

        if ($loser === 'ok') {
            expect($outcomes['B']['count'])->toBe(1);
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

it('rejects a node action that waited for a concurrently removed membership', function (): void {
    [$race, $config, $lockKey, $channelId, $senderId, $messageId] = seedExtensionRace();
    $race->table('message_race_gate')->insert(['id' => 1]);
    $race->beginTransaction();
    $worker = null;

    try {
        $service = app(ChannelService::class);
        $service->removeMember($service->find($channelId), new TestActor($senderId));
        $worker = startExtensionActionActor($config, $lockKey, 'B', $messageId, $senderId);
        $deadline = microtime(true) + 15;
        do {
            $race->select('select pg_stat_clear_snapshot()');
            $waiting = (int) $race->selectOne("select count(*) as total from pg_stat_activity activity where activity.application_name = 'chatom_extension_B' and pg_backend_pid() = any(pg_blocking_pids(activity.pid))")->total;

            if ($waiting > 0) {
                break;
            }

            if (! $worker->isRunning()) {
                throw new RuntimeException('Node worker returned before waiting for the channel lock: '.$worker->getOutput());
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);
        expect($waiting)->toBeGreaterThan(0);
        $race->commit();
        $worker->wait();
        $result = decodeExtensionActionActor($worker);
        expect($result['status'])->toBe('denied')
            ->and(extensionRaceCount($race))->toBe(0)
            ->and($race->table('chatom_outbox')->count())->toBe(1)
            ->and($race->table('chatom_outbox')->where('event', 'extension.updated')->count())->toBe(0)
            ->and($race->table('chatom_receipts')->where('state', 'committed')->count())->toBe(0)
            ->and($race->table('chatom_members')->value('left_at'))->not->toBeNull();
    } finally {
        if ($race->transactionLevel() > 0) {
            $race->rollBack();
        }

        if ($worker !== null && $worker->isRunning()) {
            $worker->stop();
        }
    }
})->skip(! TestDatabaseGuard::isPostgresProfile(), TestDatabaseGuard::PGSQL_ONLY_REASON);

it('uses the committed document when a node action waits behind a message edit', function (): void {
    [$race, $config, $lockKey, $channelId, $senderId, $messageId] = seedExtensionRace();
    $previousConnection = DB::getDefaultConnection();
    DB::setDefaultConnection('extension_race');
    $race->table('message_race_gate')->insert(['id' => 1]);
    $race->beginTransaction();
    $worker = null;

    try {
        CounterExtensionFixture::register();
        $message = Message::on('extension_race')->findOrFail($messageId);
        $content = $message->getAttribute('content');
        $content['content'][0]['attrs']['data']['label'] = 'Edited while action waits';
        app(MessageService::class)->edit(
            message: $message,
            data: new EditMessageInput(body: '', content: MessageDocument::fromArray($content), expectedRevision: 1),
            actor: new TestActor($senderId),
        );
        $worker = startExtensionActionActor($config, $lockKey, 'B', $messageId, $senderId, inspectDocument: true);
        $deadline = microtime(true) + 15;
        do {
            $race->select('select pg_stat_clear_snapshot()');
            $waiting = (int) $race->selectOne("select count(*) as total from pg_stat_activity activity where activity.application_name = 'chatom_extension_B' and pg_backend_pid() = any(pg_blocking_pids(activity.pid))")->total;

            if ($waiting > 0) {
                break;
            }

            if (! $worker->isRunning()) {
                throw new RuntimeException('Node worker returned before waiting for the edit lock: '.$worker->getOutput());
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);
        expect($waiting)->toBeGreaterThan(0);
        $race->commit();
        $worker->wait();
        $result = decodeExtensionActionActor($worker);
        expect($result['status'])->toBe('ok')
            ->and($result['document_label'])->toBe('Edited while action waits')
            ->and(extensionRaceCount($race))->toBe(1)
            ->and($race->table('chatom_receipts')->value('state'))->toBe('committed');
    } finally {
        if ($race->transactionLevel() > 0) {
            $race->rollBack();
        }

        if ($worker !== null && $worker->isRunning()) {
            $worker->stop();
        }
        DB::setDefaultConnection($previousConnection);
    }
})->skip(! TestDatabaseGuard::isPostgresProfile(), TestDatabaseGuard::PGSQL_ONLY_REASON);

/** @return array{Connection, array<string, mixed>, int, string, string, string} */
function seedExtensionRace(): array
{
    $config = TestDatabaseGuard::connectionConfigFromEnvironment();
    TestDatabaseGuard::assertSafeForDestructiveWork($config);
    IsolatedSpaceDatabase::register('extension_race');
    $config = config('database.connections.extension_race');
    $lockKey = random_int(1, 2_000_000_000);
    $channelId = 'a46304e6-b54e-47f0-ba31-897fcb5d783a';
    $senderId = 'b46304e6-b54e-47f0-ba31-897fcb5d783a';
    $messageId = 'c46304e6-b54e-47f0-ba31-897fcb5d783a';

    $space = (new Space)->id('default')->connection('extension_race');
    $space = spaceRegistryFixture(app(SpaceRegistry::class), $space)->get($space->getId());
    $builder = new SchemaFixtures;
    $builder->migrate($space);
    CounterExtensionFixture::migrate($space);
    Schema::connection('extension_race')->create('message_race_gate', function (Blueprint $table): void {
        $table->integer('id')->primary();
    });

    $race = DB::connection('extension_race');
    $now = now();
    $race->table('chatom_channels')->insert([
        'id' => $channelId,
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => $senderId,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $race->table('chatom_members')->insert([
        'id' => 'd46304e6-b54e-47f0-ba31-897fcb5d783a',
        'channel_id' => $channelId,
        'actor_type' => 'user', 'actor_id' => $senderId,
        'channel_role' => 'member',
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
        'content' => json_encode([
            'type' => 'doc',
            'content' => [[
                'type' => 'extension',
                'attrs' => [
                    'ext' => 'test.counter',
                    'instanceId' => 'cnt-race',
                    'version' => 1,
                    'fallbackText' => '[counter]',
                    'data' => ['label' => 'Votes', 'count' => 0],
                ],
            ]],
        ], JSON_THROW_ON_ERROR),
        'body' => '',
        'status' => 'sent',
        'silent' => false,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $race->table((new CounterExtension)->getTable())->insert([
        'id' => 'e46304e6-b54e-47f0-ba31-897fcb5d783a',
        'instance_id' => 'cnt-race',
        'message_id' => $messageId,
        'version' => 1,
        'data' => json_encode(['label' => 'Votes', 'count' => 0], JSON_THROW_ON_ERROR),
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    return [$race, $config, $lockKey, $channelId, $senderId, $messageId];
}

afterEach(function (): void {
    IsolatedSpaceDatabase::tearDown();
});

/**
 * @param  array<string, mixed>  $config
 */
function startExtensionActionActor(array $config, int $lockKey, string $role, string $messageId, string $senderId, bool $inspectDocument = false): Process
{
    $path = sys_get_temp_dir().'/chatom-extension-race-'.$role.'-'.bin2hex(random_bytes(4)).'.json';
    file_put_contents($path, json_encode([
        'role' => $role,
        'lock_key' => $lockKey,
        'message_id' => $messageId,
        'sender_id' => $senderId,
        'connection' => $config,
        'inspect_document' => $inspectDocument,
    ], JSON_THROW_ON_ERROR));

    $process = new Process(
        command: [PHP_BINARY, Workers::bin('extension-action-actor.php'), $path],
        cwd: dirname(__DIR__, 7).'/packages/core',
        timeout: 30,
    );
    $process->start();

    return $process;
}

/**
 * @param  array<string, Process>  $actors
 */
function waitForExtensionRaceGate(Connection $race, array $actors): void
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

    throw new RuntimeException('Extension race gate was not reached. '.json_encode($details, JSON_THROW_ON_ERROR));
}

/**
 * @return array<string, mixed>
 */
function decodeExtensionActionActor(Process $process): array
{
    $output = trim($process->getOutput());
    $line = trim((string) (array_slice(preg_split("/\r\n|\n|\r/", $output) ?: [], -1)[0] ?? ''));
    $decoded = json_decode($line, true);

    if (! is_array($decoded)) {
        throw new RuntimeException($output."\n".$process->getErrorOutput());
    }

    return $decoded;
}

function extensionRaceCount(Connection $race): int
{
    $data = $race->table((new CounterExtension)->getTable())->value('data');

    if (is_string($data)) {
        $data = json_decode($data, true);
    }

    return is_array($data) ? (int) ($data['count'] ?? 0) : 0;
}
