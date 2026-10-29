<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Exceptions\ChannelArchivedException;
use Chatom\Channels\Internal\Data\CreateChannelInput;
use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Internal\Services\ExtensionActionService;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Exceptions\NotAMemberException;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\LockedMessage;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Enums\DeleteScope;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Data\EditMessageInput;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Notifications\Contracts\IdempotentPushDriver;
use Chatom\Notifications\Contracts\PushDriver;
use Chatom\Notifications\Data\PushNotificationData;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Exceptions\InvalidPipelineException;
use Chatom\Operations\Exceptions\PipelineViolationException;
use Chatom\Operations\Internal\Models\IdempotencyReceipt;
use Chatom\Operations\Internal\Pipeline\CoreOperations;
use Chatom\Operations\Internal\Pipeline\OperationChain;
use Chatom\Operations\Internal\Pipeline\PipelineCompiler;
use Chatom\Operations\Internal\Pipeline\RunningOperation;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Outbox\Internal\Models\OutboxMessage;
use Chatom\Pins\Internal\Services\PinService;
use Chatom\Reactions\Exceptions\ReactionNotAllowedException;
use Chatom\Reactions\Internal\Services\ReactionService;
use Chatom\ReadState\Internal\Services\ReadReceiptService;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Telemetry\Contracts\SignalRecorder;
use Chatom\Telemetry\Internal\Services\RecordingSignalRecorder;
use Chatom\Testkit\DriverTesting;
use Chatom\Testkit\Internal\Actors\TestActor;
use Chatom\Testkit\Internal\Services\CounterExtension;
use Chatom\Testkit\Internal\Services\CounterExtensionFixture;
use Chatom\Testkit\Internal\Services\IsolatedSpaceDatabase;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Chatom\Testkit\PipelineTesting;
use Chatom\Testkit\SchemaFixtures;
use Chatom\Webhooks\Internal\Jobs\DeliverWebhook;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

uses(DatabaseMigrations::class);

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
    ChatomConfig::set('chatom.drivers.push', 'null');
    MatrixAfterCommitProbe::$runs = 0;
});

afterEach(function (): void {
    IsolatedSpaceDatabase::tearDown();

    if (Schema::hasTable((new CounterExtension)->getTable())) {
        CounterExtensionFixture::uninstall();
    }
});

function matrixActor(string $id = '136304e6-b54e-b7f0-ba31-897fcb5d783a'): Actor
{
    return new class($id) implements Actor
    {
        public function __construct(private readonly string $id) {}

        public function getChatomId(): string
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return 'Matrix actor';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

function matrixChannel(Actor $actor): Channel
{
    $channel = Channel::query()->create(['type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => (string) $actor->getChatomId()]);
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => $actor->getChatomId(),
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    return $channel;
}

function matrixSend(Channel $channel, Actor $actor, ?string $key = null): SendMessageInput
{
    return new SendMessageInput(channelId: (string) $channel->getKey(), sender: $actor, body: 'matrix message', clientMessageId: $key);
}

function matrixContribute(string $id, Phase $phase, string $handler, Effects $effects = Effects::None, ?string $after = null): void
{
    $stage = StageDefinition::make($id)->for('message.send')->in($phase)->effects($effects)->handledBy($handler);

    if ($after !== null) {
        $stage = $stage->after($after);
    }

    PipelineTesting::stage(app(), $stage);
    ChatomConfig::override([]);
}

function matrixCoreCompile(array $contributions): void
{
    (new PipelineCompiler)->compile(CoreOperations::definitions(), $contributions, []);
}

it('M1 rejects an attempted replacement of the mandatory core persist stage', function (): void {
    $stage = StageDefinition::make('core.persist-message')->for('message.send')->in(Phase::Persist)->handledBy(MatrixRefuseStage::class);
    expect(fn () => matrixCoreCompile([$stage]))->toThrow(InvalidPipelineException::class, 'the "core." prefix is reserved');
});

it('M2 rejects a contributed ordering cycle across the terminal rate limit', function (): void {
    $stage = StageDefinition::make('test.early')->for('message.send')->in(Phase::Validate)
        ->before('core.validate-content')->after('core.rate-limit')->handledBy(MatrixRefuseStage::class);

    try {
        matrixCoreCompile([$stage]);
        test()->fail('The invalid ordering compiled.');
    } catch (InvalidPipelineException $exception) {
        expect(implode("\n", $exception->problems()))->toContain('ordering cycle', 'cannot run after [core.rate-limit]');
    }
});

it('M3 rejects external effects inside Record', function (): void {
    $stage = StageDefinition::make('test.network')->for('message.send')->in(Phase::Record)
        ->effects(Effects::External)->handledBy(MatrixRefuseStage::class);
    expect(fn () => matrixCoreCompile([$stage]))->toThrow(InvalidPipelineException::class, 'effects [external] are not allowed in phase [record]');
});

it('M4 writes nothing or a receipt when Validate refuses a keyed send', function (): void {
    matrixContribute('test.refuse', Phase::Validate, MatrixRefuseStage::class);
    $actor = matrixActor();
    $channel = matrixChannel($actor);

    expect(fn () => app(MessageService::class)->send(matrixSend($channel, $actor, 'm4')))->toThrow(RuntimeException::class, 'matrix refusal');
    expect(Message::query()->count())->toBe(0)
        ->and(IdempotencyReceipt::query()->count())->toBe(0)
        ->and(OutboxMessage::query()->count())->toBe(0);
});

it('M5 rolls back Project failures with and without a client key', function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'matrix');
    $spy = matrixTransportSpy();
    matrixContribute('test.refuse', Phase::Project, MatrixRefuseStage::class, Effects::Db);
    Bus::fake([DeliverWebhook::class]);
    $actor = matrixActor();
    $channel = matrixChannel($actor);

    expect(fn () => app(MessageService::class)->send(matrixSend($channel, $actor)))->toThrow(RuntimeException::class, 'matrix refusal');
    expect(IdempotencyReceipt::query()->count())->toBe(0);
    expect(fn () => app(MessageService::class)->send(matrixSend($channel, $actor, 'm5')))->toThrow(RuntimeException::class, 'matrix refusal');
    expect(Message::query()->count())->toBe(0)
        ->and(OutboxMessage::query()->count())->toBe(0)
        ->and(IdempotencyReceipt::query()->value('state'))->toBe('rolled_back')
        ->and($spy->broadcasts)->toBe([]);
    Bus::assertNotDispatched(DeliverWebhook::class);
});

it('M6 discards outbox fanout when Record fails after intent staging', function (): void {
    DB::listen(static function (QueryExecuted $query): void {
        if (preg_match('/^insert.*chatom_outbox["` ]/i', $query->sql) === 1) {
            throw new RuntimeException('matrix refusal');
        }
    });
    Bus::fake([DeliverWebhook::class]);
    WebhookEndpoint::query()->create([
        'space' => 'default',
        'url' => 'https://hooks.test/matrix',
        'events' => ['message.created'],
        'signing_secret' => 'whsec_2puWbo9t6RSSrSzZWov7gSQ8xKXQbNpnWFjF4e7vO5U=',
        'is_active' => true,
    ]);
    $actor = matrixActor();
    $channel = matrixChannel($actor);

    expect(fn () => app(MessageService::class)->send(matrixSend($channel, $actor, 'm6')))->toThrow(RuntimeException::class, 'matrix refusal');
    expect(Message::query()->count())->toBe(0)
        ->and(OutboxMessage::query()->count())->toBe(0)
        ->and(WebhookDelivery::query()->count())->toBe(0)
        ->and(IdempotencyReceipt::query()->value('state'))->toBe('rolled_back');
    Bus::assertNotDispatched(DeliverWebhook::class);
});

it('M7 reports an AfterCommit failure and continues later stages', function (): void {
    matrixContribute('test.explode', Phase::AfterCommit, MatrixRefuseStage::class, Effects::External);
    matrixContribute('test.probe', Phase::AfterCommit, MatrixAfterCommitProbe::class, Effects::External, 'test.explode');
    $signals = new RecordingSignalRecorder;
    app()->instance(SignalRecorder::class, $signals);
    Exceptions::fake();
    $actor = matrixActor();
    $channel = matrixChannel($actor);

    $message = app(MessageService::class)->send(matrixSend($channel, $actor));

    expect($message->exists)->toBeTrue()
        ->and(Message::query()->count())->toBe(1)
        ->and(OutboxMessage::query()->count())->toBe(1)
        ->and(MatrixAfterCommitProbe::$runs)->toBe(1)
        ->and(collect($signals->events())->where('signal', 'SIG-AFTER-COMMIT-FAIL')->count())->toBe(1);
    Exceptions::assertReported(RuntimeException::class);
});

it('M8 replays one keyed send without duplicate broadcast, push or outbox', function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'matrix');
    ChatomConfig::set('chatom.drivers.push', 'matrix');
    $spy = matrixTransportSpy();
    $actor = matrixActor();
    $channel = matrixChannel($actor);
    ChannelMember::query()->create(['channel_id' => $channel->getKey(), 'actor_type' => 'user', 'actor_id' => '2578fb50-0843-9df3-3709-ddc32d449b49', 'channel_role' => MemberRole::Member, 'joined_at' => now(), 'notifications' => true]);
    $input = matrixSend($channel, $actor, 'm8');

    $first = app(MessageService::class)->sendWithReceipt($input);
    $second = app(MessageService::class)->sendWithReceipt($input);

    expect($first->code)->toBe(ReceiptCode::Created)
        ->and($second->code)->toBe(ReceiptCode::Replayed)
        ->and(Message::query()->count())->toBe(1)
        ->and(OutboxMessage::query()->count())->toBe(1)
        ->and($spy->broadcasts)->toHaveCount(1)
        ->and($spy->pushes)->toHaveCount(1);
});

it('M9 refuses a stage that changes the target space', function (): void {
    matrixContribute('test.retarget', Phase::Validate, MatrixRetargetStage::class);
    $actor = matrixActor();
    $channel = matrixChannel($actor);

    expect(fn () => app(MessageService::class)->send(matrixSend($channel, $actor)))->toThrow(PipelineViolationException::class, 'changed the target space');
    expect(Message::query()->count())->toBe(0)->and(OutboxMessage::query()->count())->toBe(0);
});

it('M10 rolls back and restores the connection level after a leaking Project stage', function (): void {
    matrixContribute('test.leak', Phase::Project, MatrixLeakStage::class, Effects::Db);
    $actor = matrixActor();
    $channel = matrixChannel($actor);
    $baseline = DB::connection()->transactionLevel();

    expect(fn () => app(MessageService::class)->send(matrixSend($channel, $actor)))->toThrow(PipelineViolationException::class, 'left the transaction level');
    expect(DB::connection()->transactionLevel())->toBe($baseline)
        ->and(Message::query()->count())->toBe(0)
        ->and(OutboxMessage::query()->count())->toBe(0);
});

it('M11 calls the network driver only at the test transaction baseline', function (): void {
    $baseline = DB::connection()->transactionLevel();
    ChatomConfig::set('chatom.drivers.broadcast', 'matrix');
    $spy = matrixTransportSpy($baseline);
    $actor = matrixActor();
    $channel = matrixChannel($actor);

    $message = app(MessageService::class)->send(matrixSend($channel, $actor));
    app(DeliveryRelay::class)->processSpace(SpaceId::from('default'), 100, allOrigins: true);
    expect($message->exists)->toBeTrue()
        ->and($spy->broadcasts)->toHaveCount(1)
        ->and($spy->broadcasts[0]['level'])->toBe($baseline);
});

it('M12 reauthorizes a sender after a concurrent membership removal holds the channel lock', function (): void {
    $originalSchemaRunner = app(SchemaStepRunner::class);
    $config = TestDatabaseGuard::connectionConfigFromEnvironment();
    TestDatabaseGuard::assertSafeForDestructiveWork($config);
    IsolatedSpaceDatabase::register('matrix_membership_race');
    $config = config('database.connections.matrix_membership_race');
    $space = spaceRegistryFixture(app(SpaceRegistry::class), (new Space)->id('default')->connection('matrix_membership_race'))->get('default');
    (new SchemaFixtures)->migrate($space);
    $race = DB::connection('matrix_membership_race');
    $channelId = 'a46304e6-b54e-47f0-ba31-897fcb5d783a';
    $senderId = 'b46304e6-b54e-47f0-ba31-897fcb5d783a';
    $now = now();
    $race->table('chatom_channels')->insert(['id' => $channelId, 'type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => $senderId, 'created_at' => $now, 'updated_at' => $now]);
    $race->table('chatom_members')->insert(['id' => 'c46304e6-b54e-47f0-ba31-897fcb5d783a', 'channel_id' => $channelId, 'actor_type' => 'user', 'actor_id' => $senderId, 'channel_role' => 'member', 'joined_at' => $now, 'notifications' => true, 'created_at' => $now, 'updated_at' => $now]);
    $previousConnection = DB::getDefaultConnection();
    DB::setDefaultConnection('matrix_membership_race');
    $payloadPath = sys_get_temp_dir().'/chatom-matrix-send-'.bin2hex(random_bytes(6)).'.json';
    $payload = ['connection' => $config, 'channel_id' => $channelId, 'sender_id' => $senderId];
    file_put_contents($payloadPath, json_encode($payload, JSON_THROW_ON_ERROR));
    $worker = null;
    $race->beginTransaction();

    try {
        $channels = app(ChannelService::class);
        $channels->removeMember($channels->find($channelId), new TestActor($senderId));
        $worker = new Process([PHP_BINARY, __DIR__.'/Support/matrix-send-actor.php', $payloadPath], dirname(__DIR__, 3), timeout: 30);
        $worker->start();
        $deadline = microtime(true) + 15;
        $waiting = 0;

        do {
            $race->select('select pg_stat_clear_snapshot()');
            $waiting = (int) $race->selectOne("select count(*) as total from pg_stat_activity activity where activity.application_name = 'chatom_matrix_send' and pg_backend_pid() = any(pg_blocking_pids(activity.pid))")->total;

            if ($waiting > 0) {
                break;
            }

            if (! $worker->isRunning()) {
                throw new RuntimeException('Send worker returned before waiting on the channel lock: '.$worker->getOutput().$worker->getErrorOutput());
            }

            usleep(20_000);
        } while (microtime(true) < $deadline);

        expect($waiting)->toBeGreaterThan(0);
        $race->commit();
        $worker->wait();
        $output = trim($worker->getOutput());
        $line = trim((string) (array_slice(preg_split("/\r\n|\n|\r/", $output) ?: [], -1)[0] ?? ''));
        $result = json_decode($line, true);

        expect($result['status'] ?? null)->toBe('denied')
            ->and($result['exception'] ?? null)->toBe(NotAMemberException::class)
            ->and($race->table('chatom_messages')->count())->toBe(0)
            ->and($race->table('chatom_outbox')->where('event', 'message.created')->count())->toBe(0);
    } finally {
        if ($race->transactionLevel() > 0) {
            $race->rollBack();
        }

        if ($worker instanceof Process && $worker->isRunning()) {
            $worker->stop();
        }

        DB::setDefaultConnection($previousConnection);
        ChatomConfig::resetFixtures(app());
        app()->instance(SchemaStepRunner::class, $originalSchemaRunner);
        @unlink($payloadPath);
    }
})->skip(! TestDatabaseGuard::isPostgresProfile(), TestDatabaseGuard::PGSQL_ONLY_REASON);

it('M13 sends agents through the same authorization stages and records agent origin', function (): void {
    require_once dirname(__DIR__, 3).'/packages/core/tests/Fixtures/AgentSenderTest.php';
    CaptureAgentOrigin::$observed = [];
    PipelineTesting::stage(app(), StageDefinition::make('test.capture-origin')->for('message.send')->in(Phase::AfterCommit)->after('core.dispatch-events')->handledBy(CaptureAgentOrigin::class));
    ChatomConfig::override(['chatom.actors.providers' => [PipelineBotProvider::class], 'chatom.drivers.broadcast' => 'null']);
    $agentId = 'a8d31cf3-68af-4f8d-8710-fc56aa968b8d';
    $outsiderId = 'b8d31cf3-68af-4f8d-8710-fc56aa968b8d';
    $channel = Channel::query()->create(['type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => $agentId]);
    ChannelMember::query()->create(['channel_id' => $channel->getKey(), 'actor_type' => 'bot', 'actor_id' => $agentId, 'channel_role' => MemberRole::Member, 'joined_at' => now(), 'notifications' => true]);
    $service = app(Messages::class);
    $sent = $service->send(SendMessage::text(ChannelId::from($channel->getKey()), ActorRef::of('bot', $agentId), 'agent matrix'));

    expect(CaptureAgentOrigin::$observed)->toBe([['origin' => ActorKind::Agent, 'actor' => 'bot:'.$agentId, 'message' => $sent->message->id->value]])
        ->and(Message::query()->count())->toBe(1);
    expect(fn () => $service->send(SendMessage::text(ChannelId::from($channel->getKey()), ActorRef::of('bot', $outsiderId), 'denied')))->toThrow(NotAMemberException::class);
});

it('M14 rolls each real operation back when its Project stage refuses', function (OperationChain $operation): void {
    $invoke = matrixOperationFixture($operation->id);
    MatrixRealRefuseStage::$before = matrixSnapshot();
    MatrixRealRefuseStage::$observedWrite = false;
    PipelineTesting::stage(app(), StageDefinition::make('test.refuse-real')->for($operation->id)->in(Phase::Project)->effects(Effects::Db)->handledBy(MatrixRealRefuseStage::class));
    ChatomConfig::override([]);

    if ($operation->id === 'node.act') {
        CounterExtensionFixture::register();
    }

    Event::fake([static fn (string $event): bool => str_starts_with($event, 'Chatom\\')]);

    expect($invoke)->toThrow(RuntimeException::class, 'matrix refusal');
    expect(MatrixRealRefuseStage::$observedWrite)->toBeTrue()
        ->and(matrixSnapshot())->toBe(MatrixRealRefuseStage::$before);
    Event::assertNothingDispatched();
})->with(array_combine(array_map(static fn (OperationChain $operation): string => $operation->id, CoreOperations::definitions()), CoreOperations::definitions()));

it('M15 reauthorizes every channel operation on the locked rows after a late revoke, archive, mute or demotion', function (string $operation, string $change, string $refusal): void {
    $invoke = matrixOperationFixture($operation);
    $actor = (string) matrixActor()->getChatomId();
    PipelineTesting::stage(app(), StageDefinition::make('test.late-change')->for($operation)->in(Phase::Validate)->handledBy(MatrixLateChangeStage::class));
    ChatomConfig::override([]);

    if ($operation === 'node.act') {
        CounterExtensionFixture::register();
    }

    // Applied after Authorize admitted the operation, before its Lock: only Reauthorize can still refuse it.
    MatrixLateChangeStage::$after = [];
    MatrixLateChangeStage::$change = match ($change) {
        'removed' => static fn () => DB::table('chatom_members')->where('actor_id', $actor)->update(['left_at' => now()]),
        'archived' => static fn () => DB::table('chatom_channels')->update(['archived_at' => now()]),
        'muted' => static fn () => DB::table('chatom_members')->where('actor_id', $actor)->update(['muted_until' => now()->addHour()]),
        'demoted' => static fn () => DB::table('chatom_members')->where('actor_id', $actor)->update(['channel_role' => MemberRole::Member->value]),
    };

    expect($invoke)->toThrow($refusal);
    expect(MatrixLateChangeStage::$after)->not->toBe([])
        ->and(matrixSnapshot())->toBe(MatrixLateChangeStage::$after);
})->with(matrixLateChanges());

it('M16 refuses a stage that retargets a locked row nested in a fact after Reauthorize', function (string $operation, string $reauthorize, bool $original = false): void {
    $invoke = matrixOperationFixture($operation);
    PipelineTesting::stage(app(), StageDefinition::make('test.nested-retarget')->for($operation)->in(Phase::Reauthorize)->after($reauthorize)->handledBy(MatrixNestedRetargetStage::class));
    ChatomConfig::override([]);

    if ($operation === 'node.act') {
        CounterExtensionFixture::register();
    }

    MatrixNestedRetargetStage::$retargeted = null;
    MatrixNestedRetargetStage::$original = $original;
    $before = matrixSnapshot();

    expect($invoke)->toThrow($operation === 'node.act' ? Error::class : PipelineViolationException::class, $operation === 'node.act' ? 'readonly' : 'in place');
    expect(MatrixNestedRetargetStage::$retargeted)->not->toBeNull()
        ->and(matrixSnapshot())->toBe($before);
})->with([
    'reaction.add' => ['reaction.add', 'core.reauthorize-reaction'],
    'pin.add' => ['pin.add', 'core.reauthorize-pin'],
    'member.add' => ['member.add', 'core.reauthorize-membership'],
    'message.edit' => ['message.edit', 'core.reauthorize-edit'],
    'message.delete' => ['message.delete', 'core.reauthorize-delete'],
    'node.act' => ['node.act', 'core.reauthorize-interaction'],
    // The key Eloquent deletes and saves by, moved while the current key reads unchanged.
    'pin.remove by the original key' => ['pin.remove', 'core.reauthorize-pin', true],
    'message.delete by the original key' => ['message.delete', 'core.reauthorize-delete', true],
]);

/**
 * Every refusal Reauthorize owes after a change that commits between Authorize and Lock: [operation, change, refusal].
 * Allowed by policy and therefore absent: message deletion and node actions in an archived channel, management
 * operations in an archived channel, read marks.
 *
 * @return array<string, array{0: string, 1: string, 2: class-string<Throwable>}>
 */
function matrixLateChanges(): array
{
    $management = ['channel.update', 'channel.archive', 'channel.unarchive', 'channel.delete', 'member.add', 'member.remove', 'member.change-role', 'member.mute', 'member.unmute'];
    $denied = static fn (array $operations): array => array_fill_keys($operations, ActionNotAllowedException::class);
    $matrix = [
        'removed' => [
            ...$denied([...$management, 'message.edit', 'message.delete', 'node.act']),
            'message.send' => NotAMemberException::class,
            'pin.add' => NotAMemberException::class, 'pin.remove' => NotAMemberException::class,
            'reaction.add' => ReactionNotAllowedException::class, 'reaction.remove' => ReactionNotAllowedException::class,
        ],
        'archived' => array_fill_keys(['message.send', 'message.edit', 'reaction.add', 'reaction.remove', 'pin.add', 'pin.remove'], ChannelArchivedException::class),
        'muted' => [
            ...$denied([...$management, 'message.edit', 'message.delete', 'node.act', 'pin.add', 'pin.remove']),
            'message.send' => MessageRejectedException::class,
            'reaction.add' => ReactionNotAllowedException::class, 'reaction.remove' => ReactionNotAllowedException::class,
        ],
        // The owner of the fixture channel loses its rank: no management, no pins.
        'demoted' => $denied([...$management, 'pin.add', 'pin.remove']),
    ];
    $rows = [];

    foreach ($matrix as $change => $operations) {
        foreach ($operations as $operation => $refusal) {
            $rows["{$operation} {$change}"] = [$operation, $change, $refusal];
        }
    }

    return $rows;
}

function matrixOperationFixture(string $operation): Closure
{
    $actor = matrixActor();
    $other = matrixActor('2578fb50-0843-4df3-8709-ddc32d449b49');

    if ($operation === 'node.act') {
        // Schema change before any row: on MySQL it ends the test transaction.
        CounterExtensionFixture::install();
    }

    if ($operation === 'channel.create') {
        return static fn () => app(ChannelService::class)->create(new CreateChannelInput(type: 'messaging', createdBy: ActorRef::of('user', $actor->getChatomId())));
    }

    if ($operation === 'channel.open-direct') {
        return static fn () => app(ChannelService::class)->direct($actor, $other);
    }

    $channel = matrixChannel($actor);
    ChannelMember::query()->where('channel_id', $channel->getKey())->where('actor_id', $actor->getChatomId())->update(['channel_role' => MemberRole::Owner->value]);
    $channel->refresh();

    if (str_starts_with($operation, 'channel.')) {
        if ($operation === 'channel.unarchive') {
            $channel->update(['archived_at' => now()]);
        }

        return match ($operation) {
            'channel.update' => static fn () => app(ChannelService::class)->update($channel, ['name' => 'matrix updated'], $actor, (int) $channel->fresh()->revision),
            'channel.archive' => static fn () => app(ChannelService::class)->archive($channel, $actor, (int) $channel->fresh()->revision),
            'channel.unarchive' => static fn () => app(ChannelService::class)->unarchive($channel, $actor, (int) $channel->fresh()->revision),
            'channel.delete' => static fn () => app(ChannelService::class)->delete($channel, $actor, (int) $channel->fresh()->revision),
        };
    }

    if (str_starts_with($operation, 'member.')) {
        if ($operation !== 'member.add') {
            ChannelMember::query()->create(['channel_id' => $channel->getKey(), 'actor_type' => 'user', 'actor_id' => $other->getChatomId(), 'channel_role' => MemberRole::Member, 'joined_at' => now(), 'notifications' => true, 'muted_until' => $operation === 'member.unmute' ? now()->addHour() : null]);
        }

        $member = ChannelMember::query()->where('channel_id', $channel->getKey())->where('actor_id', $other->getChatomId())->first();

        return match ($operation) {
            'member.add' => static fn () => app(ChannelService::class)->addMember($channel, $other, caller: $actor),
            'member.remove' => static fn () => app(ChannelService::class)->removeMember($channel, $other, $actor),
            'member.change-role' => static fn () => app(ChannelService::class)->updateRole($channel, $other, MemberRole::Moderator, (int) $member->revision, $actor),
            'member.mute' => static fn () => app(ChannelService::class)->mute($channel, $other, now()->addHour(), $actor),
            'member.unmute' => static fn () => app(ChannelService::class)->unmute($channel, $other, $actor),
        };
    }

    $messages = app(MessageService::class);

    if ($operation === 'message.send') {
        return static fn () => app(MessageService::class)->send(matrixSend($channel, $actor));
    }

    if ($operation === 'node.act') {
        $document = MessageDocument::fromArray([
            'type' => 'doc',
            'content' => [[
                'type' => 'extension',
                'attrs' => [
                    'ext' => CounterExtensionFixture::SLUG,
                    'instanceId' => 'matrix-counter',
                    'version' => 1,
                    'fallbackText' => '[counter]',
                    'data' => ['label' => 'Votes', 'count' => 0],
                ],
            ]],
        ]);
        $message = $messages->send(new SendMessageInput(channelId: (string) $channel->getKey(), sender: $actor, body: '', content: $document));

        return static fn () => app(ExtensionActionService::class)->act($message, 'matrix-counter', 'increment', null, $actor);
    }

    if ($operation === 'read.mark') {
        ChannelMember::query()->create(['channel_id' => $channel->getKey(), 'actor_type' => 'user', 'actor_id' => $other->getChatomId(), 'channel_role' => MemberRole::Member, 'joined_at' => now(), 'notifications' => true]);
        $message = $messages->send(matrixSend($channel, $other));

        return static fn () => app(ReadReceiptService::class)->markRead($channel, $actor, $message);
    }

    $message = $messages->send(matrixSend($channel, $actor));

    if (str_starts_with($operation, 'message.')) {
        return match ($operation) {
            'message.edit' => static fn () => app(MessageService::class)->edit($message, EditMessageInput::forMessage($message, 'matrix edited'), $actor),
            'message.delete' => static fn () => app(MessageService::class)->delete($message, $actor, DeleteScope::Everyone, (int) $message->fresh()->revision),
        };
    }

    if (str_starts_with($operation, 'reaction.')) {
        $reactions = app(ReactionService::class);

        if ($operation === 'reaction.remove') {
            $reactions->add($message, $actor, '👍');
        }

        return $operation === 'reaction.add'
            ? static fn () => app(ReactionService::class)->add($message, $actor, '👍')
            : static fn () => app(ReactionService::class)->remove($message, $actor, '👍');
    }

    $pins = app(PinService::class);

    if ($operation === 'pin.remove') {
        $pins->pin($message, $actor);
    }

    return $operation === 'pin.add'
        ? static fn () => app(PinService::class)->pin($message, $actor)
        : static fn () => app(PinService::class)->unpin($message, $actor);
}

function matrixSnapshot(): array
{
    $rows = [];

    foreach (['chatom_channels', 'chatom_members', 'chatom_messages', 'chatom_reactions', 'chatom_pins', 'chatom_mentions', 'chatom_outbox', 'chatom_receipts', (new CounterExtension)->getTable()] as $table) {
        if (! Schema::hasTable($table)) {
            continue;
        }

        $items = DB::table($table)->get()->map(static fn (object $row): array => (array) $row)->all();
        usort($items, static fn (array $left, array $right): int => strcmp(json_encode($left, JSON_THROW_ON_ERROR), json_encode($right, JSON_THROW_ON_ERROR)));
        $rows[$table] = $items;
    }

    return $rows;
}

final class MatrixRealRefuseStage implements Stage
{
    public static array $before = [];

    public static bool $observedWrite = false;

    public function handle(OperationContext $context): void
    {
        self::$observedWrite = matrixSnapshot() !== self::$before;

        throw new RuntimeException('matrix refusal');
    }
}

final class MatrixRefuseStage implements Stage
{
    public function handle(OperationContext $context): void
    {
        throw new RuntimeException('matrix refusal');
    }
}

final class MatrixAfterCommitProbe implements Stage
{
    public static int $runs = 0;

    public function handle(OperationContext $context): void
    {
        self::$runs++;
    }
}

final class MatrixRetargetStage implements Stage
{
    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof SendMessageInput);
        $context->replaceCommand(new SendMessageInput(channelId: $input->channelId, sender: $input->sender, body: $input->body, space: 'other'));
    }
}

final class MatrixLeakStage implements Stage
{
    public function handle(OperationContext $context): void
    {
        DB::connection($context->connection())->beginTransaction();
    }
}

function matrixTransportSpy(?int $baseline = null): stdClass
{
    $spy = new stdClass;
    $spy->broadcasts = [];
    $spy->pushes = [];
    DriverTesting::register(app(), 'broadcast', 'matrix', static fn (): BroadcastDriver => new class($spy, $baseline) implements BroadcastDriver
    {
        public function __construct(private readonly stdClass $spy, private readonly ?int $baseline) {}

        public function toChannel(SpaceId $space, string $channelId, string $event, array $payload): void
        {
            $level = DB::connection()->transactionLevel();

            if ($this->baseline !== null && $level > $this->baseline) {
                throw new RuntimeException('network called inside transaction');
            }

            $this->spy->broadcasts[] = ['channel' => $channelId, 'event' => $event, 'level' => $level];
        }

        public function toUser(ActorRef $actor, string $event, array $payload): void {}

        public function toPresence(SpaceId $space, string $channelId, string $event, array $payload): void {}
    });
    DriverTesting::register(app(), 'push', 'matrix', static fn (): PushDriver => new class($spy) implements IdempotentPushDriver
    {
        public function __construct(private readonly stdClass $spy) {}

        public function send(ActorRef $recipient, PushNotificationData $notification): void
        {
            $this->spy->pushes[] = [$recipient];
        }

        public function sendIdempotent(ActorRef $recipient, PushNotificationData $notification, string $idempotencyKey): void
        {
            if (! isset($this->spy->seen[$idempotencyKey])) {
                $this->spy->seen[$idempotencyKey] = true;
                $this->send($recipient, $notification);
            }
        }

        public function sendBulk(array $recipients, PushNotificationData $notification): void
        {
            $this->spy->pushes[] = $recipients;
        }
    });

    return $spy;
}

/** Applies a state change once, between Authorize and Lock, and records the rows right after it. */
final class MatrixLateChangeStage implements Stage
{
    public static ?Closure $change = null;

    /** @var array<string, list<array<string, mixed>>> */
    public static array $after = [];

    public function handle(OperationContext $context): void
    {
        if (self::$change instanceof Closure) {
            (self::$change)();
            self::$change = null;
            self::$after = matrixSnapshot();
        }
    }
}

/** Points the first model nested inside a fact (a locked transition context's row) at another key. */
final class MatrixNestedRetargetStage implements Stage
{
    public static ?string $retargeted = null;

    /** Retarget the original key Eloquent writes by and keep the current key as it was. */
    public static bool $original = false;

    public function handle(OperationContext $context): void
    {
        assert($context instanceof RunningOperation);

        if ($context->operation() === 'node.act') {
            self::$retargeted = 'immutable locked message snapshot';
            $context->get(LockedMessage::class)->snapshot->channel = ChannelId::from('0192f3a4-5b6c-7d8e-9f01-23456789abcd');
        }

        foreach ($context->facts() as $class => $fact) {
            if (! $fact instanceof Model && self::retarget(get_object_vars($fact), $class, 0)) {
                return;
            }
        }
    }

    /** @param  array<array-key, mixed>  $values */
    private static function retarget(array $values, string $path, int $depth): bool
    {
        foreach ($values as $key => $value) {
            if ($value instanceof Model && $depth > 0) {
                $key = $value->getKey();
                $value->setAttribute($value->getKeyName(), '0192f3a4-5b6c-7d8e-9f01-23456789abcd');

                if (self::$original) {
                    $value->syncOriginalAttribute($value->getKeyName())->setAttribute($value->getKeyName(), $key);
                }

                self::$retargeted = $path.'.'.$key;

                return true;
            }

            if (is_object($value) && ! $value instanceof Model && $depth < 3 && self::retarget(get_object_vars($value), $path.'.'.$key, $depth + 1)) {
                return true;
            }
        }

        return false;
    }
}
