<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Tests\Unit;

use AgenTools\Chatom\AssistantProvider;
use AgenTools\Chatom\Bridge\AgentRouteGuard;
use AgenTools\Chatom\Bridge\BridgeAccess;
use AgenTools\Chatom\Bridge\BridgeFailure;
use AgenTools\Chatom\Bridge\BridgeScope;
use AgenTools\Chatom\Bridge\IncomingConsumer;
use AgenTools\Chatom\Bridge\IncomingDelivery;
use AgenTools\Chatom\Bridge\OutgoingDelivery;
use AgenTools\Chatom\Bridge\TextResponsePublisher;
use AgenTools\Chatom\Contracts\AssistantDirectory;
use AgenTools\Chatom\Contracts\IncomingInbox;
use AgenTools\Chatom\Contracts\IncomingSelection;
use AgenTools\Chatom\Contracts\OwnerDeliveryGate;
use AgenTools\Chatom\Contracts\OwnerVisibility;
use AgenTools\Chatom\Data\AssistantActor;
use AgenTools\Chatom\Data\DeliveryIntent;
use AgenTools\Chatom\Data\InboxAcceptance;
use AgenTools\Chatom\Data\IncomingInput;
use AgenTools\Chatom\Data\IncomingTarget;
use AgenTools\Chatom\Data\ResponseIdentity;
use AgenTools\Chatom\Data\SourceReference;
use AgenTools\Chatom\Lifecycle\SourceLifecycle;
use AgenTools\Chatom\Schema\AgentRoutesSchema;
use AgenTools\Chatom\SourceAccess;
use AgenTools\Chatom\TranscriptPlugin;
use AgenTools\Chatom\TranscriptServiceProvider;
use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Agents\Contracts\Agent;
use Chatom\Agents\Contracts\AgentTrigger;
use Chatom\Agents\Contracts\DurableAgentReply;
use Chatom\Agents\Data\AgentDefinition;
use Chatom\Agents\Data\AgentInvocation;
use Chatom\Agents\Data\AgentMessageSnapshot;
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Authorization\Data\AccessDecision;
use Chatom\Authorization\Data\AuthorizedChannel;
use Chatom\Authorization\Data\LockedChannel;
use Chatom\Authorization\Enums\ChannelAccessIntent;
use Chatom\Capabilities\Internal\CapabilityRegistry;
use Chatom\Channels\Contracts\GrantableAction;
use Chatom\Channels\Data\ChannelId;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Messages\Data\DeleteMessage;
use Chatom\Messages\Data\EditMessage;
use Chatom\Messages\Data\FindMessage;
use Chatom\Messages\Data\FindMessages;
use Chatom\Messages\Data\MessageHistory;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Data\PurgeMessage;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Data\SendMessageResult;
use Chatom\Messages\Data\ViewerMessageHistory;
use Chatom\Messages\Enums\MessageReadVisibility;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Exceptions\MessageNotFoundException;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Exceptions\ReceiptConflictException;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Outbox\Data\DeliveryDefinition;
use Chatom\Outbox\Data\DeliveryId;
use Chatom\Outbox\Data\DeliveryRecord;
use Chatom\Outbox\Data\DeliverySource;
use Chatom\Outbox\Data\OutboxRecord;
use Chatom\Outbox\DeliveryWriter;
use Chatom\Outbox\OutboxWriter;
use Chatom\Plugins\Internal\CompiledPluginGraph;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Schema\Internal\Contracts\SchemaWriter;
use Chatom\Schema\Internal\Data\SchemaObject;
use Chatom\Schema\Internal\Services\LiveSchemaWriter;
use Chatom\Schema\Internal\Services\SpaceSchemaFactory;
use Chatom\Schema\Internal\Steps\V1\CreateOutbox;
use Chatom\Schema\Internal\Steps\V1\CreateOutboxDeliveries;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\TenantKey;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Support\Data\Page;
use Closure;
use Composer\Autoload\ClassLoader;
use DateTimeImmutable;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use InvalidArgumentException;
use LogicException;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

foreach (ClassLoader::getRegisteredLoaders() as $loader) {
    $root = dirname(__DIR__, 4);
    $loader->addPsr4('AgenTools\\Chatom\\', $root.'/integrations/agentools-chatom/src/', prepend: true);
    $loader->addPsr4('AgenTools\\Chatom\\Tests\\', $root.'/integrations/agentools-chatom/tests/', prepend: true);
}

final class SingleTriggerRouteTest extends TestCase
{
    private const string BOT_ID = '00000000-0000-4000-8000-000000000010';

    private const string CHANNEL_ID = '00000000-0000-4000-8000-000000000020';

    private const string CHANNEL_ID_2 = '00000000-0000-4000-8000-000000000021';

    private const string MESSAGE_UUID = '00000000-0000-4000-8000-000000000030';

    public function testFailClosedRoutingAndMutualExclusionAcrossRealSpaceBackedOutboxAndCapturePaths(): void
    {
        $env = $this->makeSpaceEnvironment(tablePrefix: 'sp1');
        $spaceId = SpaceId::from('default');
        $human = ActorRef::of(ActorRef::USER, '00000000-0000-4000-8000-000000000001');
        $snapshot = $this->makeMessageSnapshot(self::MESSAGE_UUID, $human);
        $trigger = $this->makeAgentTrigger($human, self::MESSAGE_UUID);
        $record = $this->makeCoreOutboxRecord('evt-outbox-001', self::MESSAGE_UUID, $human);

        // 1) Unconfigured guard fails CLOSED on both outbox and capture (0 targets admitted).
        $unconfigured = new AgentRouteGuard;
        self::assertFalse($unconfigured->isConfigured());
        self::assertFalse($unconfigured->shouldTrigger($trigger));
        $unconfiguredConsumer = $this->makeIncomingConsumer($env, $snapshot, $unconfigured);
        self::assertSame([], $unconfiguredConsumer->resolveTriggers($env['space'], $record));
        self::assertFalse($unconfiguredConsumer->consume($env['space'], $record));
        self::assertCount(0, $this->stagedDeliveries($env));

        // 2) Space-backed guard with NO row in agent_routes fails CLOSED on both paths.
        $bridgeAccess = $this->makeBridgeAccess($env, $snapshot);
        $guard = AgentRouteGuard::forSpace(
            transactions: $env['transactions'],
            spaces: $env['spaces'],
            actors: $env['actors'],
            scope: $env['scope'],
            inbox: $env['inbox'],
            selection: $env['selection'],
            messages: $env['messageReader']($snapshot),
            lifecycle: $env['lifecycle'],
            access: $bridgeAccess,
        );
        self::assertTrue($guard->isConfigured());
        $consumer = $this->makeIncomingConsumer($env, $snapshot, $guard);
        self::assertSame([], $consumer->resolveTriggers($env['space'], $record));
        self::assertFalse($consumer->consume($env['space'], $record));
        self::assertFalse($guard->shouldTrigger($trigger));

        // 3) route = 'capture' -> outbox is NO-OP (0), capture triggers (1) and admits lifecycle + binding.
        $guard->assign(self::BOT_ID, self::CHANNEL_ID, AgentRouteGuard::ROUTE_CAPTURE, $spaceId);
        self::assertSame([], $consumer->resolveTriggers($env['space'], $record));
        self::assertFalse($consumer->consume($env['space'], $record));
        self::assertTrue($guard->shouldTrigger($trigger));
        self::assertSame(self::MESSAGE_UUID, $guard->captureTriggerKey($trigger));

        // 4) route = 'outbox' on a fresh message -> capture is NO-OP (0), outbox admits (1).
        $outboxMsgId = '00000000-0000-4000-8000-000000000032';
        $outboxSnapshot = $this->makeMessageSnapshot($outboxMsgId, $human);
        $outboxTrigger = $this->makeAgentTrigger($human, $outboxMsgId);
        $outboxRecord = $this->makeCoreOutboxRecord('evt-outbox-002', $outboxMsgId, $human);
        $outboxConsumer = $this->makeIncomingConsumer($env, $outboxSnapshot, $guard);

        $guard->assign(self::BOT_ID, self::CHANNEL_ID, AgentRouteGuard::ROUTE_OUTBOX, $spaceId);
        self::assertFalse($guard->shouldTrigger($outboxTrigger));
        self::assertNull($guard->captureTriggerKey($outboxTrigger));
        $triggers = $outboxConsumer->resolveTriggers($env['space'], $outboxRecord);
        self::assertCount(1, $triggers);
        self::assertSame($outboxMsgId, $triggers[0]['trigger_key']);
        self::assertTrue($outboxConsumer->consume($env['space'], $outboxRecord));
        self::assertCount(1, $this->stagedDeliveries($env));
    }

    public function testProductionOutboxAndCaptureAdmissionChainsConvergeOnSingleTurnByMessageUuid(): void
    {
        $env = $this->makeSpaceEnvironment(tablePrefix: 'sp1');
        $spaceId = SpaceId::from('default');
        $human = ActorRef::of(ActorRef::USER, '00000000-0000-4000-8000-000000000001');
        $snapshot = $this->makeMessageSnapshot(self::MESSAGE_UUID, $human);
        $messageReader = $env['messageReader']($snapshot);

        // Two different outbox event IDs for the SAME message UUID produce identical key() and hash().
        $source = SourceReference::fromArray(['owner' => 'chatom', 'id' => self::MESSAGE_UUID, 'channel_id' => self::CHANNEL_ID]);
        $target = new IncomingTarget(self::BOT_ID, 'policy-v1');
        $inputA = new IncomingInput('org:t1', $spaceId, $spaceId, 'evt-outbox-A', 'message.created', $source, 1, $target);
        $inputB = new IncomingInput('org:t1', $spaceId, $spaceId, 'evt-outbox-B', 'message.created', $source, 1, $target);

        self::assertSame(self::MESSAGE_UUID, $inputA->triggerKey());
        self::assertSame($inputA->key(), $inputB->key());
        self::assertSame($inputA->hash(), $inputB->hash());
        self::assertSame(self::MESSAGE_UUID, $inputA->toArray()['trigger_key']);

        // Tampering trigger_key in serialized envelope is rejected.
        $tampered = $inputA->toArray();
        $tampered['trigger_key'] = 'evt-outbox-A';
        $tamperRejected = false;
        try {
            IncomingInput::fromArray($tampered);
        } catch (BridgeFailure $failure) {
            $tamperRejected = $failure->reason === 'INPUT_INVALID';
        }
        self::assertTrue($tamperRejected);

        // Real production chain #1 (OUTBOX): IncomingConsumer::consume() -> IncomingDelivery::deliver() -> SQLite IncomingInbox.
        $bridgeAccess = $this->makeBridgeAccess($env, $snapshot);
        $guard = AgentRouteGuard::forSpace(
            transactions: $env['transactions'],
            spaces: $env['spaces'],
            actors: $env['actors'],
            scope: $env['scope'],
            inbox: $env['inbox'],
            selection: $env['selection'],
            messages: $messageReader,
            lifecycle: $env['lifecycle'],
            access: $bridgeAccess,
        );
        $guard->assign(self::BOT_ID, self::CHANNEL_ID, AgentRouteGuard::ROUTE_OUTBOX, $spaceId);
        $consumer = $this->makeIncomingConsumer($env, $snapshot, $guard);
        $outboxRecord = $this->makeCoreOutboxRecord('evt-outbox-999', self::MESSAGE_UUID, $human);

        self::assertTrue($consumer->consume($env['space'], $outboxRecord));
        $deliveries = $this->stagedDeliveries($env);
        self::assertCount(1, $deliveries);

        $staged = $deliveries[0];
        self::assertSame(IncomingInput::VERSION_CURRENT, $staged['payload']['version']);
        self::assertSame(self::MESSAGE_UUID, $staged['payload']['trigger_key']);
        $outboxInput = IncomingInput::fromArray($staged['payload']);
        self::assertSame($outboxInput->key(), $staged['destinationKey']);

        $deliveryHandler = new IncomingDelivery($env['inbox'], $bridgeAccess, $messageReader, $env['actors'], $guard);
        $deliveryRecord = new DeliveryRecord(
            deliveryId: DeliveryId::from($staged['deliveryId']),
            source: DeliverySource::event($outboxRecord->eventId),
            sourceEventId: $outboxRecord->eventId,
            space: $spaceId,
            key: IncomingConsumer::KEY,
            destinationKey: $staged['destinationKey'],
            version: IncomingInput::VERSION_CURRENT,
            attempt: 1,
            payload: $staged['payload'],
            scope: [],
        );
        $deliveryResult = $deliveryHandler->deliver($deliveryRecord);
        self::assertSame('succeeded', $deliveryResult->outcome->value);

        // Rolling deploy race: route flips to CAPTURE and CaptureAgentInvocations also fires in source tx
        // before DurableAgentHandler::handle() runs for the same message!
        $guard->assign(self::BOT_ID, self::CHANNEL_ID, AgentRouteGuard::ROUTE_CAPTURE, $spaceId);
        self::assertTrue($guard->shouldTrigger($this->makeAgentTrigger($human, self::MESSAGE_UUID)));

        $invocation = new AgentInvocation(
            tenant: null,
            space: $spaceId,
            channel: ChannelId::from(self::CHANNEL_ID),
            message: new AgentMessageSnapshot(
                id: MessageId::from(self::MESSAGE_UUID),
                sender: $human,
                content: MessageDocument::fromPlainText('Hello assistant'),
                position: 1,
                revision: 1,
            ),
            agent: ActorRef::of(AssistantProvider::TYPE, self::BOT_ID),
            handlerKey: AgentRouteGuard::CAPTURE_HANDLER_KEY,
            handlerVersion: 1,
            invocationKey: 'inv-capture-777',
            channelType: 'messaging',
            depth: 0,
        );

        $captureInput = $guard->incomingInputFromInvocation($invocation);
        self::assertSame($outboxInput->triggerKey(), $captureInput->triggerKey());
        self::assertSame($outboxInput->key(), $captureInput->key());
        self::assertSame($outboxInput->hash(), $captureInput->hash());

        $guard->handle($invocation, $this->makeNoopReply());

        // Real turn persistence boundary must hold EXACTLY 1 turn row!
        $turnCount = (int) $env['pdo']->query('SELECT COUNT(*) FROM agt_turns')->fetchColumn();
        $storedTriggerKey = (string) $env['pdo']->query('SELECT trigger_key FROM agt_turns LIMIT 1')->fetchColumn();
        self::assertSame(1, $turnCount);
        self::assertSame(self::MESSAGE_UUID, $storedTriggerKey);
    }

    public function testCustomAgentAliasAndTrustedCoreDepthAreSuppressedOnRealOutboxPayload(): void
    {
        $env = $this->makeSpaceEnvironment(
            tablePrefix: 'sp1',
            actorKinds: [
                ActorRef::USER => ActorKind::Human,
                AssistantProvider::TYPE => ActorKind::Agent,
                'support_agent' => ActorKind::Agent,
            ],
        );
        $spaceId = SpaceId::from('default');
        $guard = AgentRouteGuard::forSpace(
            transactions: $env['transactions'],
            spaces: $env['spaces'],
            actors: $env['actors'],
            scope: $env['scope'],
            maxBotHops: 0,
        );
        $guard->assign(self::BOT_ID, self::CHANNEL_ID, AgentRouteGuard::ROUTE_OUTBOX, $spaceId);

        // (a) Custom agent provider alias `support_agent` declaring ActorKind::Agent,
        // using the exact core PersistMessage outbox payload shape (NO sender_kind or bot_hops fields).
        $customAgent = ActorRef::of('support_agent', '00000000-0000-4000-8000-000000000777');
        $agentSnapshot = $this->makeMessageSnapshot(self::MESSAGE_UUID, $customAgent);
        $agentRecord = $this->makeCoreOutboxRecord('message.created:'.self::MESSAGE_UUID, self::MESSAGE_UUID, $customAgent);
        $consumer = $this->makeIncomingConsumer($env, $agentSnapshot, $guard);

        self::assertSame([], $consumer->resolveTriggers($env['space'], $agentRecord));
        self::assertFalse($consumer->consume($env['space'], $agentRecord));
        self::assertCount(0, $this->stagedDeliveries($env));

        // (b) Capture route also suppresses custom agent alias and non-zero depth.
        $guard->assign(self::BOT_ID, self::CHANNEL_ID, AgentRouteGuard::ROUTE_CAPTURE, $spaceId);
        self::assertFalse($guard->shouldTrigger($this->makeAgentTrigger($customAgent, self::MESSAGE_UUID, ActorKind::Human)));
        $human = ActorRef::of(ActorRef::USER, '00000000-0000-4000-8000-000000000001');
        self::assertFalse($guard->shouldTrigger($this->makeAgentTrigger($human, self::MESSAGE_UUID, ActorKind::Human, depth: 1)));

        // (c) Trusted `chatom.agent.depth` in messages.extra_data suppresses outbox admission when maxBotHops=0.
        $guard->assign(self::BOT_ID, self::CHANNEL_ID, AgentRouteGuard::ROUTE_OUTBOX, $spaceId);
        $deepMsgId = '00000000-0000-4000-8000-000000000039';
        $env['connection']->table($env['space']->table('messages'))->insert([
            'id' => $deepMsgId,
            'extra_data' => json_encode(['chatom.agent.depth' => 1], JSON_THROW_ON_ERROR),
        ]);
        $deepSnapshot = $this->makeMessageSnapshot($deepMsgId, $human);
        $deepRecord = $this->makeCoreOutboxRecord('message.created:'.$deepMsgId, $deepMsgId, $human);
        $deepConsumer = $this->makeIncomingConsumer($env, $deepSnapshot, $guard);

        self::assertSame([], $deepConsumer->resolveTriggers($env['space'], $deepRecord));
        self::assertFalse($deepConsumer->consume($env['space'], $deepRecord));
    }

    public function testMessageEditConsumeNormalizesInvalidationCauseAndNeverTriggersTurn(): void
    {
        $env = $this->makeSpaceEnvironment(tablePrefix: 'sp1');
        $spaceId = SpaceId::from('default');
        $human = ActorRef::of(ActorRef::USER, '00000000-0000-4000-8000-000000000001');
        $snapshot = $this->makeMessageSnapshot(self::MESSAGE_UUID, $human);

        $guard = AgentRouteGuard::forSpace(
            transactions: $env['transactions'],
            spaces: $env['spaces'],
            actors: $env['actors'],
            scope: $env['scope'],
        );
        $guard->assign(self::BOT_ID, self::CHANNEL_ID, AgentRouteGuard::ROUTE_OUTBOX, $spaceId);
        $consumer = $this->makeIncomingConsumer($env, $snapshot, $guard);

        $editRecord = new OutboxRecord(
            eventId: 'evt-edit-1',
            event: 'message.edit',
            payload: [
                'id' => self::MESSAGE_UUID,
                'channel_id' => self::CHANNEL_ID,
                '__resource_revision' => 2,
            ],
            topic: self::CHANNEL_ID,
        );

        // Direct consume() on `message.edit` must succeed without INVALIDATION_INVALID and normalize cause to `message.updated`.
        self::assertSame([], $consumer->resolveTriggers($env['space'], $editRecord));
        self::assertTrue($consumer->consume($env['space'], $editRecord));

        $allStaged = $this->stagedDeliveries($env);
        $turnDeliveries = array_values(array_filter(
            $allStaged,
            static fn (array $d): bool => $d['key'] === IncomingConsumer::KEY,
        ));
        self::assertSame([], $turnDeliveries);

        $invalidationDeliveries = array_values(array_filter(
            $allStaged,
            static fn (array $d): bool => $d['key'] === SourceLifecycle::DELIVERY,
        ));
        self::assertNotEmpty($invalidationDeliveries);
        self::assertSame('message.updated', $invalidationDeliveries[0]['payload']['cause']);

        // Capture route ignores edited messages unless an explicit regeneration command anchored to messageUuid is supplied.
        $guard->assign(self::BOT_ID, self::CHANNEL_ID, AgentRouteGuard::ROUTE_CAPTURE, $spaceId);
        $editedTrigger = $this->makeAgentTrigger($human, self::MESSAGE_UUID, editedAt: new DateTimeImmutable('2026-12-14T12:05:00+00:00'));
        self::assertFalse($guard->shouldTrigger($editedTrigger));
        self::assertNull($guard->captureTriggerKey($editedTrigger));
        self::assertSame(
            self::MESSAGE_UUID,
            $guard->captureTriggerKey($editedTrigger, explicitRegenerate: true, regenerateCommandId: 'cmd-001'),
        );
    }

    public function testRegisteredSqliteSchemaEnforcesRouteAndReceiptConstraintsAndPluginWiresDurableAgent(): void
    {
        // 1) Verify TranscriptPlugin registers AgentRoutesSchema and durable AgentDefinition with AgentRouteGuard.
        $plugin = new TranscriptPlugin;
        $registrar = new PluginRegistrar('agentools.chatom');
        $plugin->contribute($registrar);
        $declarations = $registrar->declarations();

        $schemaIds = array_map(
            static fn (mixed $def): string => is_object($def) ? $def->id : (string) $def,
            $declarations['schema'] ?? [],
        );
        self::assertContains(TranscriptPlugin::ROUTES_SCHEMA_ID, $schemaIds);

        /** @var list<AgentDefinition> $agents */
        $agents = $declarations['agents'] ?? [];
        self::assertCount(1, $agents);
        self::assertSame(AssistantProvider::TYPE, $agents[0]->actorType);
        self::assertTrue($agents[0]->durable);
        self::assertSame(AgentRouteGuard::class, $agents[0]->trigger);
        self::assertSame(AgentRouteGuard::class, $agents[0]->handler);
        self::assertSame(AgentRouteGuard::CAPTURE_HANDLER_KEY, $agents[0]->handlerKey);

        $assistantActor = new AssistantActor(self::BOT_ID, 'Assistant');
        self::assertInstanceOf(Agent::class, $assistantActor);
        self::assertSame($agents[0]->handlerKey, $assistantActor->handlerKey());

        // 2) Verify registered SpaceSchema + LiveSchemaWriter SQLite migration enforces CHECK triggers on INSERT & UPDATE.
        $env = $this->makeSpaceEnvironment(tablePrefix: 'sp1');
        $routesTable = $env['space']->table(AgentRoutesSchema::ROUTES_TABLE);
        $receiptsTable = $env['space']->table(AgentRoutesSchema::DELIVERY_RECEIPTS_TABLE);

        $invalidRouteInsert = false;
        try {
            $env['connection']->table($routesTable)->insert([
                'bot_id' => 'b1',
                'channel_id' => 'c1',
                'route' => 'invalid_route',
            ]);
        } catch (QueryException) {
            $invalidRouteInsert = true;
        }
        self::assertTrue($invalidRouteInsert, 'Registered SQLite schema must reject invalid route on INSERT.');

        $env['connection']->table($routesTable)->insert([
            'bot_id' => 'b1',
            'channel_id' => 'c1',
            'route' => 'outbox',
        ]);
        $invalidRouteUpdate = false;
        try {
            $env['connection']->table($routesTable)
                ->where('bot_id', 'b1')
                ->where('channel_id', 'c1')
                ->update(['route' => 'both']);
        } catch (QueryException) {
            $invalidRouteUpdate = true;
        }
        self::assertTrue($invalidRouteUpdate, 'Registered SQLite schema must reject invalid route on UPDATE.');

        $invalidReceiptState = false;
        try {
            $env['connection']->table($receiptsTable)->insert([
                'client_message_id' => 'del-bad',
                'payload_hash' => str_repeat('a', 64),
                'state' => 'bogus',
                'space_id' => 'default',
                'channel_id' => 'c1',
                'message_id' => null,
                'revision' => null,
            ]);
        } catch (QueryException) {
            $invalidReceiptState = true;
        }
        self::assertTrue($invalidReceiptState, 'Registered SQLite schema must reject invalid receipt state.');
    }

    public function testOutgoingDeliveryRequiresDurableStoreAndPreventsConcurrentCrossChannelDuplicatesAndReconcilesUncertainCommits(): void
    {
        $env = $this->makeSpaceEnvironment(tablePrefix: 'sp1');
        $human = ActorRef::of(ActorRef::USER, '00000000-0000-4000-8000-000000000001');
        $snapshotCh1 = $this->makeMessageSnapshot(self::MESSAGE_UUID, $human, self::CHANNEL_ID);
        $snapshotCh2 = $this->makeMessageSnapshot('00000000-0000-4000-8000-000000000031', $human, self::CHANNEL_ID_2);
        $this->seedOpenSource($env, $snapshotCh1);
        $this->seedOpenSource($env, $snapshotCh2);

        $access = $this->makeBridgeAccess($env, $snapshotCh1, $snapshotCh2);
        $ownerGate = new class implements OwnerDeliveryGate
        {
            public function assertCurrent(DeliveryIntent $intent, string $fence): void {}
        };

        // Composite-uniqueness destination store matching core Chatom's (channel_id, sender_type, sender_id, client_message_id).
        $compositeMessages = $this->makeCompositeUniqueMessagesStore();

        // 1) Missing durable receipt store must be rejected at construction (never optional!).
        $rejectedMissingStore = false;
        try {
            new OutgoingDelivery($compositeMessages, $ownerGate, $access);
        } catch (InvalidArgumentException) {
            $rejectedMissingStore = true;
        }
        self::assertTrue($rejectedMissingStore, 'OutgoingDelivery must require a durable receipt store.');

        // 2) Concurrent different-intent collision on the SAME delivery_id across TWO DIFFERENT CHANNELS:
        // Worker 1 claims delivery_id first; WHILE Worker 1 is inside Messages::send(), Worker 2 attempts
        // to publish a different intent (channel 2) under the SAME delivery_id.
        // Worker 2 must fail with DELIVERY_PAYLOAD_CONFLICT BEFORE calling Messages::send() -> only 1 message created!
        $receiptPdo = new PDO('sqlite::memory:');
        $receiptPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $worker1 = OutgoingDelivery::fromPdo($compositeMessages, $ownerGate, $access, $receiptPdo);
        $worker2 = OutgoingDelivery::fromPdo($compositeMessages, $ownerGate, $access, $receiptPdo);
        $publisher1 = new TextResponsePublisher($worker1);
        $publisher2 = new TextResponsePublisher($worker2);

        $deliveryId = 'delivery-concurrent-001';
        $spaceId = SpaceId::from('default');
        $inputCh1 = $this->makeIncomingInput($spaceId, self::CHANNEL_ID, self::MESSAGE_UUID);
        $inputCh2 = $this->makeIncomingInput($spaceId, self::CHANNEL_ID_2, '00000000-0000-4000-8000-000000000031');
        $response1 = ResponseIdentity::fromArray([
            'assistant_ref' => self::BOT_ID,
            'session_ref' => 'session-1',
            'turn_ref' => 'turn-1',
            'response_version' => 1,
            'state' => 'final',
            'supersedes' => null,
        ]);

        $worker2Conflict = false;
        $worker2SendCallsBefore = 0;
        $worker2SendCallsAfter = 0;
        $compositeMessages->onBeforeInsert = static function () use (
            &$worker2Conflict,
            &$worker2SendCallsBefore,
            &$worker2SendCallsAfter,
            $compositeMessages,
            $publisher2,
            $deliveryId,
            $spaceId,
            $inputCh2,
            $response1,
        ): void {
            $compositeMessages->onBeforeInsert = null;
            $worker2SendCallsBefore = $compositeMessages->sendCalls;
            try {
                $publisher2->publishText(
                    deliveryId: $deliveryId,
                    tenant: null,
                    space: $spaceId,
                    destination: ChannelId::from(self::CHANNEL_ID_2),
                    responseRef: 'resp-ch2',
                    response: $response1,
                    body: 'Conflicting destination body',
                    input: $inputCh2,
                    policyRevision: 'policy-v1',
                    fence: 'fence-2',
                );
            } catch (BridgeFailure $failure) {
                $worker2Conflict = $failure->reason === 'DELIVERY_PAYLOAD_CONFLICT';
            }
            $worker2SendCallsAfter = $compositeMessages->sendCalls;
        };

        $first = $publisher1->publishText(
            deliveryId: $deliveryId,
            tenant: null,
            space: $spaceId,
            destination: ChannelId::from(self::CHANNEL_ID),
            responseRef: 'resp-1',
            response: $response1,
            body: 'Authoritative response body',
            input: $inputCh1,
            policyRevision: 'policy-v1',
            fence: 'fence-1',
            citations: [['source' => SourceReference::fromArray(['owner' => 'chatom', 'id' => self::MESSAGE_UUID, 'channel_id' => self::CHANNEL_ID]), 'revision' => 1]],
            artifacts: [['source' => SourceReference::fromArray(['owner' => 'artifacts', 'id' => 'art-1'])]],
            actions: [['source' => SourceReference::fromArray(['owner' => 'actions', 'id' => 'act-1'])]],
        );

        self::assertTrue($worker2Conflict, 'Concurrent worker with different intent must hit DELIVERY_PAYLOAD_CONFLICT.');
        self::assertSame($worker2SendCallsBefore, $worker2SendCallsAfter, 'Conflicting worker must never invoke Messages::send().');
        self::assertCount(1, $compositeMessages->stored, 'Exactly 1 message must exist in destination store.');
        self::assertSame(1, $first['revision']);
        self::assertSame(ReceiptCode::Created, $first['receipt']);

        // Verify TextResponsePublisher attached all 4 canonical AgenTools extension nodes.
        $extSlugs = array_values(array_map(
            static fn (array $attrs): string => (string) ($attrs['ext'] ?? ''),
            $compositeMessages->stored[0]->content->extensionNodes(),
        ));
        self::assertSame(['agentools.response', 'agentools.ai-citation', 'agentools.artifact-ref', 'agentools.action-ref'], $extSlugs);

        // 3) Original revision replay: even if the stored message is mutated to revision 2 later,
        // replaying with the same delivery_id and identical payload returns original revision=1 without calling send().
        $compositeMessages->bumpRevision($first['message_id'], 2);
        $sendsBeforeReplay = $compositeMessages->sendCalls;
        $replay = $publisher1->publishText(
            deliveryId: $deliveryId,
            tenant: null,
            space: $spaceId,
            destination: ChannelId::from(self::CHANNEL_ID),
            responseRef: 'resp-1',
            response: $response1,
            body: 'Authoritative response body',
            input: $inputCh1,
            policyRevision: 'policy-v1',
            fence: 'fence-1',
            citations: [['source' => SourceReference::fromArray(['owner' => 'chatom', 'id' => self::MESSAGE_UUID, 'channel_id' => self::CHANNEL_ID]), 'revision' => 1]],
            artifacts: [['source' => SourceReference::fromArray(['owner' => 'artifacts', 'id' => 'art-1'])]],
            actions: [['source' => SourceReference::fromArray(['owner' => 'actions', 'id' => 'act-1'])]],
        );
        self::assertSame($first['message_id'], $replay['message_id']);
        self::assertSame(1, $replay['revision'], 'Replay must return the original committed revision.');
        self::assertSame(ReceiptCode::Replayed, $replay['receipt']);
        self::assertSame($sendsBeforeReplay, $compositeMessages->sendCalls, 'Committed replay must not re-call Messages::send().');

        // 4) Uncertain commit + durable reconciliation:
        // send() commits message M2 to Chatom, then throws a transient transport error.
        $deliveryId2 = 'delivery-uncertain-002';
        $response2 = ResponseIdentity::fromArray([
            'assistant_ref' => self::BOT_ID,
            'session_ref' => 'session-1',
            'turn_ref' => 'turn-2',
            'response_version' => 1,
            'state' => 'final',
            'supersedes' => null,
        ]);
        $compositeMessages->throwAfterInsertOnce = true;

        $unknownThrown = false;
        try {
            $publisher1->publishText(
                deliveryId: $deliveryId2,
                tenant: null,
                space: $spaceId,
                destination: ChannelId::from(self::CHANNEL_ID),
                responseRef: 'resp-2',
                response: $response2,
                body: 'Uncertain commit body',
                input: $inputCh1,
                policyRevision: 'policy-v1',
                fence: 'fence-2',
            );
        } catch (BridgeFailure $failure) {
            $unknownThrown = $failure->reason === 'DELIVERY_UNKNOWN';
        }
        self::assertTrue($unknownThrown);
        self::assertCount(2, $compositeMessages->stored);

        // While in 'claimed' state, a conflicting payload MUST still be rejected before send()!
        $conflictWhileClaimed = false;
        try {
            $publisher1->publishText(
                deliveryId: $deliveryId2,
                tenant: null,
                space: $spaceId,
                destination: ChannelId::from(self::CHANNEL_ID),
                responseRef: 'resp-2',
                response: $response2,
                body: 'Mutated body after crash',
                input: $inputCh1,
                policyRevision: 'policy-v1',
                fence: 'fence-2',
            );
        } catch (BridgeFailure $failure) {
            $conflictWhileClaimed = $failure->reason === 'DELIVERY_PAYLOAD_CONFLICT';
        }
        self::assertTrue($conflictWhileClaimed);

        // Retrying with the identical payload reconciles cleanly to 'committed' with the original message!
        $reconciled = $publisher1->publishText(
            deliveryId: $deliveryId2,
            tenant: null,
            space: $spaceId,
            destination: ChannelId::from(self::CHANNEL_ID),
            responseRef: 'resp-2',
            response: $response2,
            body: 'Uncertain commit body',
            input: $inputCh1,
            policyRevision: 'policy-v1',
            fence: 'fence-2',
        );
        self::assertSame($compositeMessages->stored[1]->id->value, $reconciled['message_id']);
        self::assertSame(1, $reconciled['revision']);
        self::assertSame(ReceiptCode::Replayed, $reconciled['receipt']);
        self::assertCount(2, $compositeMessages->stored, 'Reconciliation must not create a duplicate message.');

        // 5) Space-backed transactional OutgoingDelivery::forSpace() works cleanly against migrated space table.
        $spaceDelivery = OutgoingDelivery::forSpace($compositeMessages, $ownerGate, $access, $env['transactions'], $env['spaces']);
        $spacePublisher = new TextResponsePublisher($spaceDelivery);
        $response3 = ResponseIdentity::fromArray([
            'assistant_ref' => self::BOT_ID,
            'session_ref' => 'session-1',
            'turn_ref' => 'turn-3',
            'response_version' => 1,
            'state' => 'final',
            'supersedes' => null,
        ]);
        $spaceResult = $spacePublisher->publishText(
            deliveryId: 'delivery-space-003',
            tenant: null,
            space: $spaceId,
            destination: ChannelId::from(self::CHANNEL_ID),
            responseRef: 'resp-3',
            response: $response3,
            body: 'Space transactional body',
            input: $inputCh1,
            policyRevision: 'policy-v1',
            fence: 'fence-3',
        );
        $spaceReplay = $spacePublisher->publishText(
            deliveryId: 'delivery-space-003',
            tenant: null,
            space: $spaceId,
            destination: ChannelId::from(self::CHANNEL_ID),
            responseRef: 'resp-3',
            response: $response3,
            body: 'Space transactional body',
            input: $inputCh1,
            policyRevision: 'policy-v1',
            fence: 'fence-3',
        );
        self::assertSame($spaceResult['message_id'], $spaceReplay['message_id']);
        self::assertSame(ReceiptCode::Replayed, $spaceReplay['receipt']);
    }

    public function testCaptureOnlyTurnAdmitsLifecycleAndPublishesResponseWithoutPreSeeding(): void
    {
        $env = $this->makeSpaceEnvironment(tablePrefix: 'sp1');
        $spaceId = SpaceId::from('default');
        $human = ActorRef::of(ActorRef::USER, '00000000-0000-4000-8000-000000000001');
        $snapshot = $this->makeMessageSnapshot(self::MESSAGE_UUID, $human);
        $bridgeAccess = $this->makeBridgeAccess($env, $snapshot);

        $guard = AgentRouteGuard::forSpace(
            transactions: $env['transactions'],
            spaces: $env['spaces'],
            actors: $env['actors'],
            scope: $env['scope'],
            inbox: $env['inbox'],
            selection: $env['selection'],
            messages: ($env['messageReader'])($snapshot),
            lifecycle: $env['lifecycle'],
            access: $bridgeAccess,
        );
        $guard->assign(self::BOT_ID, self::CHANNEL_ID, AgentRouteGuard::ROUTE_CAPTURE, $spaceId);

        // Step 1: Outbox consumer is a strict no-op for capture-only routes (0 outbox deliveries).
        $consumer = $this->makeIncomingConsumer($env, $snapshot, $guard);
        $outboxRecord = $this->makeCoreOutboxRecord('evt-capture-only-1', self::MESSAGE_UUID, $human);
        self::assertSame([], $consumer->resolveTriggers($env['space'], $outboxRecord));
        self::assertFalse($consumer->consume($env['space'], $outboxRecord));
        self::assertCount(0, $this->stagedDeliveries($env));

        // Step 2: CaptureAgentInvocations::record() runs inside the SAME source transaction and calls shouldTrigger().
        // No lifecycle rows exist before shouldTrigger() (ZERO pre-seeding!).
        $sourcesTable = $env['space']->table('agentools_sources');
        self::assertSame(0, (int) $env['pdo']->query("SELECT COUNT(*) FROM {$sourcesTable}")->fetchColumn());
        self::assertTrue($guard->shouldTrigger($this->makeAgentTrigger($human, self::MESSAGE_UUID)));
        self::assertSame(1, (int) $env['pdo']->query("SELECT COUNT(*) FROM {$sourcesTable} WHERE admitted = 1 AND closed = 0")->fetchColumn());

        // Step 3: DurableAgentHandler::handle() validates the persisted lifecycle admission and admits 1 turn.
        $invocation = new AgentInvocation(
            tenant: null,
            space: $spaceId,
            channel: ChannelId::from(self::CHANNEL_ID),
            message: new AgentMessageSnapshot(
                id: MessageId::from(self::MESSAGE_UUID),
                sender: $human,
                content: MessageDocument::fromPlainText('Hello assistant'),
                position: 1,
                revision: 1,
            ),
            agent: ActorRef::of(AssistantProvider::TYPE, self::BOT_ID),
            handlerKey: AgentRouteGuard::CAPTURE_HANDLER_KEY,
            handlerVersion: 1,
            invocationKey: 'inv-capture-only-1',
            channelType: 'messaging',
            depth: 0,
        );
        $guard->handle($invocation, $this->makeNoopReply());
        self::assertSame(1, (int) $env['pdo']->query('SELECT COUNT(*) FROM agt_turns')->fetchColumn());

        // Step 4: Assistant publishes response through TextResponsePublisher -> OutgoingDelivery without SOURCE_SUPERSEDED!
        $ownerGate = new class implements OwnerDeliveryGate
        {
            public function assertCurrent(DeliveryIntent $intent, string $fence): void {}
        };
        $compositeMessages = $this->makeCompositeUniqueMessagesStore();
        $receiptPdo = new PDO('sqlite::memory:');
        $receiptPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $publisher = new TextResponsePublisher(OutgoingDelivery::fromPdo($compositeMessages, $ownerGate, $bridgeAccess, $receiptPdo));

        $captureInput = $guard->incomingInputFromInvocation($invocation);
        $published = $publisher->publishText(
            deliveryId: 'delivery-capture-only-1',
            tenant: null,
            space: $spaceId,
            destination: ChannelId::from(self::CHANNEL_ID),
            responseRef: 'resp-cap-1',
            response: ResponseIdentity::fromArray([
                'assistant_ref' => self::BOT_ID,
                'session_ref' => 'session-cap-1',
                'turn_ref' => 'turn-cap-1',
                'response_version' => 1,
                'state' => 'final',
                'supersedes' => null,
            ]),
            body: 'Capture-only reply',
            input: $captureInput,
            policyRevision: 'policy-v1',
            fence: 'fence-cap-1',
        );

        self::assertSame(ReceiptCode::Created, $published['receipt']);
        self::assertSame(1, $published['revision']);
        self::assertSame(1, $compositeMessages->sendCalls);
        self::assertCount(1, $compositeMessages->stored);

        // Step 5: Invalidation closes the source and prevents reopen or subsequent capture admission.
        // Explicitly select $secondBot in IncomingSelection so this regression isolates SourceLifecycle closure itself.
        $source = SourceReference::fromArray(['owner' => 'chatom', 'id' => self::MESSAGE_UUID, 'channel_id' => self::CHANNEL_ID]);
        $env['lifecycle']->invalidate($spaceId, $source, 2, 'evt-hide-cap-1', 'message.hidden');

        $secondBot = '00000000-0000-4000-8000-000000000019';
        $multiSelection = new class(self::BOT_ID, $secondBot) implements IncomingSelection
        {
            public function __construct(private string $first, private string $second) {}

            public function targets(SpaceId $origin, MessageSnapshot $message): array
            {
                return [
                    new IncomingTarget($this->first, 'policy-v1'),
                    new IncomingTarget($this->second, 'policy-v1'),
                ];
            }
        };
        $closedGuard = AgentRouteGuard::forSpace(
            transactions: $env['transactions'],
            spaces: $env['spaces'],
            actors: $env['actors'],
            scope: $env['scope'],
            inbox: $env['inbox'],
            selection: $multiSelection,
            messages: ($env['messageReader'])($snapshot),
            lifecycle: $env['lifecycle'],
            access: $bridgeAccess,
        );
        $closedGuard->assign($secondBot, self::CHANNEL_ID, AgentRouteGuard::ROUTE_CAPTURE, $spaceId);
        $closedTrigger = new AgentTrigger(
            space: $spaceId,
            channel: ChannelId::from(self::CHANNEL_ID),
            message: $this->makeAgentTrigger($human, self::MESSAGE_UUID)->message,
            agent: ActorRef::of(AssistantProvider::TYPE, $secondBot),
            channelType: 'messaging',
            depth: 0,
        );
        self::assertFalse($closedGuard->shouldTrigger($closedTrigger));
        self::assertNull($closedGuard->findCaptureBinding($spaceId, $secondBot, self::CHANNEL_ID, self::MESSAGE_UUID));
    }

    public function testCaptureRetriesReuseImmutablePolicyBindingRejectUnselectedAndValidateAck(): void
    {
        $env = $this->makeSpaceEnvironment(tablePrefix: 'sp1');
        $spaceId = SpaceId::from('default');
        $human = ActorRef::of(ActorRef::USER, '00000000-0000-4000-8000-000000000001');
        $snapshot = $this->makeMessageSnapshot(self::MESSAGE_UUID, $human);
        $bridgeAccess = $this->makeBridgeAccess($env, $snapshot);

        $currentTargets = [new IncomingTarget(self::BOT_ID, 'policy-v1')];
        $dynamicSelection = new class($currentTargets) implements IncomingSelection
        {
            /** @param list<IncomingTarget> $targets */
            public function __construct(private array &$targets) {}

            public function targets(SpaceId $origin, MessageSnapshot $message): array
            {
                return $this->targets;
            }
        };

        $guard = AgentRouteGuard::forSpace(
            transactions: $env['transactions'],
            spaces: $env['spaces'],
            actors: $env['actors'],
            scope: $env['scope'],
            inbox: $env['inbox'],
            selection: $dynamicSelection,
            messages: ($env['messageReader'])($snapshot),
            lifecycle: $env['lifecycle'],
            access: $bridgeAccess,
        );
        $guard->assign(self::BOT_ID, self::CHANNEL_ID, AgentRouteGuard::ROUTE_CAPTURE, $spaceId);

        // 1) Commit-time capture binds policy-v1 durably inside the source transaction.
        self::assertTrue($guard->shouldTrigger($this->makeAgentTrigger($human, self::MESSAGE_UUID)));

        $invocation = new AgentInvocation(
            tenant: null,
            space: $spaceId,
            channel: ChannelId::from(self::CHANNEL_ID),
            message: new AgentMessageSnapshot(
                id: MessageId::from(self::MESSAGE_UUID),
                sender: $human,
                content: MessageDocument::fromPlainText('Hello assistant'),
                position: 1,
                revision: 1,
            ),
            agent: ActorRef::of(AssistantProvider::TYPE, self::BOT_ID),
            handlerKey: AgentRouteGuard::CAPTURE_HANDLER_KEY,
            handlerVersion: 1,
            invocationKey: 'inv-policy-stable-1',
            channelType: 'messaging',
            depth: 0,
        );

        // Initial delivery under policy-v1 succeeds.
        $guard->handle($invocation, $this->makeNoopReply());
        self::assertSame(1, (int) $env['pdo']->query('SELECT COUNT(*) FROM agt_turns')->fetchColumn());

        // 2) Host policy mutates to policy-v2 (and later becomes empty) BEFORE delivery retry.
        // Retry must reuse immutable policy-v1 without INPUT_PAYLOAD_CONFLICT!
        $currentTargets = [new IncomingTarget(self::BOT_ID, 'policy-v2')];
        $guard->handle($invocation, $this->makeNoopReply());
        self::assertSame('policy-v1', $guard->incomingInputFromInvocation($invocation)->target->policyRevision);
        self::assertSame(1, (int) $env['pdo']->query('SELECT COUNT(*) FROM agt_turns')->fetchColumn());

        // 3) Unselected assistant (empty selection on fresh message) is rejected at both shouldTrigger() and handle();
        // NEVER fabricates `capture.v1`!
        $freshMsgId = '00000000-0000-4000-8000-000000000038';
        $freshSnapshot = $this->makeMessageSnapshot($freshMsgId, $human);
        $freshAccess = $this->makeBridgeAccess($env, $snapshot, $freshSnapshot);
        $currentTargets = [];

        $freshGuard = AgentRouteGuard::forSpace(
            transactions: $env['transactions'],
            spaces: $env['spaces'],
            actors: $env['actors'],
            scope: $env['scope'],
            inbox: $env['inbox'],
            selection: $dynamicSelection,
            messages: ($env['messageReader'])($snapshot, $freshSnapshot),
            lifecycle: $env['lifecycle'],
            access: $freshAccess,
        );
        self::assertFalse($freshGuard->shouldTrigger($this->makeAgentTrigger($human, $freshMsgId)));

        $unselectedInvocation = new AgentInvocation(
            tenant: null,
            space: $spaceId,
            channel: ChannelId::from(self::CHANNEL_ID),
            message: new AgentMessageSnapshot(
                id: MessageId::from($freshMsgId),
                sender: $human,
                content: MessageDocument::fromPlainText('Unselected'),
                position: 2,
                revision: 1,
            ),
            agent: ActorRef::of(AssistantProvider::TYPE, self::BOT_ID),
            handlerKey: AgentRouteGuard::CAPTURE_HANDLER_KEY,
            handlerVersion: 1,
            invocationKey: 'inv-unselected-1',
            channelType: 'messaging',
            depth: 0,
        );
        $freshGuard->handle($unselectedInvocation, $this->makeNoopReply());
        self::assertSame(1, (int) $env['pdo']->query('SELECT COUNT(*) FROM agt_turns')->fetchColumn());

        // 4) Corrupted InboxAcceptance acknowledgement must throw OWNER_ACK_INVALID (parity with IncomingDelivery).
        $badAckInbox = new class implements IncomingInbox
        {
            public function accept(IncomingInput $input): InboxAcceptance
            {
                return new InboxAcceptance($input->key(), str_repeat('0', 64), '', '');
            }
        };
        $badAckGuard = AgentRouteGuard::forSpace(
            transactions: $env['transactions'],
            spaces: $env['spaces'],
            actors: $env['actors'],
            scope: $env['scope'],
            inbox: $badAckInbox,
            selection: $dynamicSelection,
            messages: ($env['messageReader'])($snapshot),
            lifecycle: $env['lifecycle'],
            access: $bridgeAccess,
        );
        $ackRejected = false;
        try {
            $badAckGuard->handle($invocation, $this->makeNoopReply());
        } catch (BridgeFailure $failure) {
            $ackRejected = $failure->reason === 'OWNER_ACK_INVALID';
        }
        self::assertTrue($ackRejected, 'AgentRouteGuard::handle() must validate InboxAcceptance.');
    }

    public function testMixedVersionRollingDeployAndLegacyDeliveryIntentExportCompatibility(): void
    {
        $env = $this->makeSpaceEnvironment(tablePrefix: 'sp1');
        $spaceId = SpaceId::from('default');
        $human = ActorRef::of(ActorRef::USER, '00000000-0000-4000-8000-000000000001');
        $snapshot = $this->makeMessageSnapshot(self::MESSAGE_UUID, $human);
        $this->seedOpenSource($env, $snapshot);
        $bridgeAccess = $this->makeBridgeAccess($env, $snapshot);

        // Actual pre-deploy base-format (eb6141bc) v1 outbox payload: 11 keys, NO `trigger_key`,
        // event-based legacy destination_key.
        $legacyEventId = 'evt-predeploy-v1-001';
        $legacyPayload = [
            'version' => 1,
            'tenant' => null,
            'origin' => 'default',
            'space' => 'default',
            'event_id' => $legacyEventId,
            'family' => 'message.created',
            'source' => ['owner' => 'chatom', 'id' => self::MESSAGE_UUID, 'channel_id' => self::CHANNEL_ID],
            'revision' => 1,
            'assistant' => self::BOT_ID,
            'destination_revision' => 'policy-v1',
            'audience_policy' => 'agentools.initial-text.v1',
        ];
        $legacyDestinationKey = \AgenTools\Chatom\Bridge\BridgeKeys::hash([
            'v' => 1,
            'tenant' => \AgenTools\Chatom\Bridge\BridgeKeys::tenant(null),
            'origin' => 'default',
            'event' => $legacyEventId,
            'assistant' => self::BOT_ID,
        ]);

        // 1) Unfenced v1 delivery on a non-atomic inbox defers retryably (prevents rolling-deploy race/retry duplicate);
        //    once legacy writers are fenced, it succeeds and normalizes turn trigger_key to chatom_message_uuid!
        $guard = AgentRouteGuard::forSpace(
            transactions: $env['transactions'],
            spaces: $env['spaces'],
            actors: $env['actors'],
            scope: $env['scope'],
            inbox: $env['inbox'],
            selection: $env['selection'],
            messages: ($env['messageReader'])($snapshot),
            lifecycle: $env['lifecycle'],
            access: $bridgeAccess,
        );
        $unfencedHandler = new IncomingDelivery($env['inbox'], $bridgeAccess, ($env['messageReader'])($snapshot), $env['actors'], $guard);
        $legacyRecord = new DeliveryRecord(
            deliveryId: DeliveryId::from('01945c00-0000-7000-8000-000000001001'),
            source: DeliverySource::event($legacyEventId),
            sourceEventId: $legacyEventId,
            space: $spaceId,
            key: IncomingConsumer::KEY,
            destinationKey: $legacyDestinationKey,
            version: 1,
            attempt: 1,
            payload: $legacyPayload,
            scope: [],
        );
        $unfencedReason = null;
        try {
            $unfencedHandler->deliver($legacyRecord);
        } catch (BridgeFailure $failure) {
            $unfencedReason = $failure->reason;
        }
        self::assertSame('LEGACY_WRITERS_NOT_FENCED', $unfencedReason);
        self::assertSame(0, (int) $env['pdo']->query('SELECT COUNT(*) FROM agt_turns')->fetchColumn());

        $deliveryHandler = new IncomingDelivery(
            $env['inbox'],
            $bridgeAccess,
            ($env['messageReader'])($snapshot),
            $env['actors'],
            $guard,
            legacyWritersFenced: true,
        );
        $legacyResult = $deliveryHandler->deliver($legacyRecord);
        self::assertSame('succeeded', $legacyResult->outcome->value);
        self::assertSame(1, (int) $env['pdo']->query('SELECT COUNT(*) FROM agt_turns')->fetchColumn());
        self::assertSame(self::MESSAGE_UUID, (string) $env['pdo']->query('SELECT trigger_key FROM agt_turns LIMIT 1')->fetchColumn());

        // 2) New v2 delivery for the SAME message UUID converges onto the EXACT same turn (1 total row)!
        $v2Input = new IncomingInput(
            tenant: null,
            origin: $spaceId,
            space: $spaceId,
            eventId: 'evt-postdeploy-v2-002',
            family: 'message.created',
            source: SourceReference::fromArray(['owner' => 'chatom', 'id' => self::MESSAGE_UUID, 'channel_id' => self::CHANNEL_ID]),
            revision: 1,
            target: new IncomingTarget(self::BOT_ID, 'policy-v1'),
            triggerKey: self::MESSAGE_UUID,
            version: IncomingInput::VERSION_CURRENT,
        );
        $v2Record = new DeliveryRecord(
            deliveryId: DeliveryId::from('01945c00-0000-7000-8000-000000001002'),
            source: DeliverySource::event('evt-postdeploy-v2-002'),
            sourceEventId: 'evt-postdeploy-v2-002',
            space: $spaceId,
            key: IncomingConsumer::KEY,
            destinationKey: $v2Input->transportKey(),
            version: IncomingInput::VERSION_CURRENT,
            attempt: 1,
            payload: $v2Input->toArray(),
            scope: [],
        );
        $v2Result = $deliveryHandler->deliver($v2Record);
        self::assertSame('succeeded', $v2Result->outcome->value);
        self::assertSame(1, (int) $env['pdo']->query('SELECT COUNT(*) FROM agt_turns')->fetchColumn());

        // 3) Strict legacy decoding rejects extra `trigger_key` in a v1 payload or wrong legacy destinationKey.
        $badV1Record = new DeliveryRecord(
            deliveryId: DeliveryId::from('01945c00-0000-7000-8000-000000001003'),
            source: DeliverySource::event($legacyEventId),
            sourceEventId: $legacyEventId,
            space: $spaceId,
            key: IncomingConsumer::KEY,
            destinationKey: $v2Input->key(),
            version: 1,
            attempt: 1,
            payload: $legacyPayload,
            scope: [],
        );
        self::assertSame('permanent_failure', $deliveryHandler->deliver($badV1Record)->outcome->value);

        // 4) Previously persisted base-format DeliveryIntent export restores cleanly and preserves its EXACT hash!
        $response = ResponseIdentity::fromArray([
            'assistant_ref' => self::BOT_ID,
            'session_ref' => 'session-legacy-1',
            'turn_ref' => 'turn-legacy-1',
            'response_version' => 1,
            'state' => 'final',
            'supersedes' => null,
        ]);
        $document = TextResponsePublisher::buildDocument('Legacy persisted response', $response);
        $legacyInput = IncomingInput::fromArray($legacyPayload);
        $expectedKey = (new DeliveryIntent(null, $spaceId, ChannelId::from(self::CHANNEL_ID), 'resp-legacy-1', $response, $document, $legacyInput, 'policy-v1'))->key();
        $legacyExport = [
            'v' => 1,
            'key' => $expectedKey,
            'response_ref' => 'resp-legacy-1',
            'response' => $response->toArray(),
            'content' => $document->toArray(),
            'input' => $legacyPayload,
            'policy_revision' => 'policy-v1',
        ];
        $expectedLegacyHash = \AgenTools\Chatom\Bridge\BridgeKeys::hash($legacyExport);

        $restored = DeliveryIntent::restore($legacyExport);
        self::assertSame($legacyExport, $restored->export());
        self::assertSame($expectedLegacyHash, $restored->hash());
    }

    public function testStandalonePdoRejectsAmbientTransactionBeforeDestinationSend(): void
    {
        $env = $this->makeSpaceEnvironment(tablePrefix: 'sp1');
        $spaceId = SpaceId::from('default');
        $human = ActorRef::of(ActorRef::USER, '00000000-0000-4000-8000-000000000001');
        $snapshotCh1 = $this->makeMessageSnapshot(self::MESSAGE_UUID, $human, self::CHANNEL_ID);
        $snapshotCh2 = $this->makeMessageSnapshot('00000000-0000-4000-8000-000000000031', $human, self::CHANNEL_ID_2);
        $this->seedOpenSource($env, $snapshotCh1);
        $this->seedOpenSource($env, $snapshotCh2);

        $access = $this->makeBridgeAccess($env, $snapshotCh1, $snapshotCh2);
        $ownerGate = new class implements OwnerDeliveryGate
        {
            public function assertCurrent(DeliveryIntent $intent, string $fence): void {}
        };
        $compositeMessages = $this->makeCompositeUniqueMessagesStore();
        $receiptPdo = new PDO('sqlite::memory:');
        $receiptPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        AgentRoutesSchema::installOnPdo($receiptPdo);

        $publisher = new TextResponsePublisher(OutgoingDelivery::fromPdo($compositeMessages, $ownerGate, $access, $receiptPdo));
        $response = ResponseIdentity::fromArray([
            'assistant_ref' => self::BOT_ID,
            'session_ref' => 'session-tx-1',
            'turn_ref' => 'turn-tx-1',
            'response_version' => 1,
            'state' => 'final',
            'supersedes' => null,
        ]);

        // Caller opens an ambient transaction on the standalone receipt PDO connection.
        $receiptPdo->beginTransaction();
        $ambientRejected = false;
        try {
            $publisher->publishText(
                deliveryId: 'delivery-ambient-001',
                tenant: null,
                space: $spaceId,
                destination: ChannelId::from(self::CHANNEL_ID),
                responseRef: 'resp-tx-1',
                response: $response,
                body: 'Should never reach Messages::send()',
                input: $this->makeIncomingInput($spaceId, self::CHANNEL_ID, self::MESSAGE_UUID),
                policyRevision: 'policy-v1',
                fence: 'fence-tx-1',
            );
        } catch (BridgeFailure $failure) {
            $ambientRejected = $failure->reason === 'RECEIPT_STORE_AMBIENT_TRANSACTION';
        }
        $receiptPdo->rollBack();

        self::assertTrue($ambientRejected, 'Standalone PDO mode must reject ambient caller transactions.');
        self::assertSame(0, $compositeMessages->sendCalls, 'Messages::send() must never be called under an ambient PDO transaction.');
        self::assertCount(0, $compositeMessages->stored);

        // Once outside the ambient transaction, channel A commits durably and conflicting channel B is blocked.
        $committed = $publisher->publishText(
            deliveryId: 'delivery-ambient-001',
            tenant: null,
            space: $spaceId,
            destination: ChannelId::from(self::CHANNEL_ID),
            responseRef: 'resp-tx-1',
            response: $response,
            body: 'Committed to channel A',
            input: $this->makeIncomingInput($spaceId, self::CHANNEL_ID, self::MESSAGE_UUID),
            policyRevision: 'policy-v1',
            fence: 'fence-tx-1',
        );
        self::assertSame(ReceiptCode::Created, $committed['receipt']);

        $crossChannelConflict = false;
        try {
            $publisher->publishText(
                deliveryId: 'delivery-ambient-001',
                tenant: null,
                space: $spaceId,
                destination: ChannelId::from(self::CHANNEL_ID_2),
                responseRef: 'resp-tx-2',
                response: $response,
                body: 'Conflicting channel B',
                input: $this->makeIncomingInput($spaceId, self::CHANNEL_ID_2, '00000000-0000-4000-8000-000000000031'),
                policyRevision: 'policy-v1',
                fence: 'fence-tx-2',
            );
        } catch (BridgeFailure $failure) {
            $crossChannelConflict = $failure->reason === 'DELIVERY_PAYLOAD_CONFLICT';
        }
        self::assertTrue($crossChannelConflict);
        self::assertCount(1, $compositeMessages->stored);
    }

    public function testUncertainReconciliationPreservesCreationRevisionAcrossModerationAndOutboxEvidence(): void
    {
        $env = $this->makeSpaceEnvironment(tablePrefix: 'sp1');
        $spaceId = SpaceId::from('default');
        $human = ActorRef::of(ActorRef::USER, '00000000-0000-4000-8000-000000000001');
        $snapshot = $this->makeMessageSnapshot(self::MESSAGE_UUID, $human);
        $this->seedOpenSource($env, $snapshot);
        $access = $this->makeBridgeAccess($env, $snapshot);
        $ownerGate = new class implements OwnerDeliveryGate
        {
            public function assertCurrent(DeliveryIntent $intent, string $fence): void {}
        };
        $compositeMessages = $this->makeCompositeUniqueMessagesStore();
        $receiptPdo = new PDO('sqlite::memory:');
        $receiptPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $publisher = new TextResponsePublisher(OutgoingDelivery::fromPdo($compositeMessages, $ownerGate, $access, $receiptPdo));

        $response = ResponseIdentity::fromArray([
            'assistant_ref' => self::BOT_ID,
            'session_ref' => 'session-rev-1',
            'turn_ref' => 'turn-rev-1',
            'response_version' => 1,
            'state' => 'final',
            'supersedes' => null,
        ]);
        $input = $this->makeIncomingInput($spaceId, self::CHANNEL_ID, self::MESSAGE_UUID);

        // Initial send commits at destination with revision=1 then throws (uncertain commit).
        $compositeMessages->throwAfterInsertOnce = true;
        $unknown = false;
        try {
            $publisher->publishText('delivery-rev-001', null, $spaceId, ChannelId::from(self::CHANNEL_ID), 'resp-rev-1', $response, 'Body rev 1', $input, 'policy-v1', 'fence-1');
        } catch (BridgeFailure $failure) {
            $unknown = $failure->reason === 'DELIVERY_UNKNOWN';
        }
        self::assertTrue($unknown);
        self::assertCount(1, $compositeMessages->stored);

        // Moderation advances the destination message revision from 1 to 7 BEFORE recovery!
        $createdMessageId = $compositeMessages->stored[0]->id->value;
        $compositeMessages->bumpRevision($createdMessageId, 7);

        // Reconciliation retry must recover creation revision 1, NEVER persisting mutable replay revision 7!
        $reconciled = $publisher->publishText('delivery-rev-001', null, $spaceId, ChannelId::from(self::CHANNEL_ID), 'resp-rev-1', $response, 'Body rev 1', $input, 'policy-v1', 'fence-1');
        self::assertSame($createdMessageId, $reconciled['message_id']);
        self::assertSame(1, $reconciled['revision'], 'Reconciled receipt must preserve creation revision 1, not mutable revision 7.');
        self::assertSame(ReceiptCode::Replayed, $reconciled['receipt']);

        $persistedRevision = (int) $receiptPdo->query("SELECT revision FROM agentools_delivery_receipts WHERE client_message_id = 'delivery-rev-001'")->fetchColumn();
        self::assertSame(1, $persistedRevision);

        // Space-backed reconciliation also recovers immutable creation revision from outbox `message.created:<id>` evidence.
        $outboxTable = $env['space']->table('outbox');
        $env['connection']->table($outboxTable)->insert([
            'id' => '01945c00-0000-7000-8000-000000009001',
            'event_id' => 'message.created:'.$createdMessageId,
            'space' => 'default',
            'topic' => self::CHANNEL_ID,
            'event' => 'message.created',
            'payload' => json_encode(['id' => $createdMessageId, '__resource_revision' => 1], JSON_THROW_ON_ERROR),
            'available_at' => '2026-12-14 12:00:00',
            'status' => 'settled',
            'attempts' => 0,
            'created_at' => '2026-12-14 12:00:00',
            'updated_at' => '2026-12-14 12:00:00',
        ]);
        $spacePublisher = new TextResponsePublisher(
            OutgoingDelivery::forSpace($compositeMessages, $ownerGate, $access, $env['transactions'], $env['spaces']),
        );
        $spaceReconciled = $spacePublisher->publishText('delivery-rev-001', null, $spaceId, ChannelId::from(self::CHANNEL_ID), 'resp-rev-1', $response, 'Body rev 1', $input, 'policy-v1', 'fence-1');
        self::assertSame($createdMessageId, $spaceReconciled['message_id']);
        self::assertSame(1, $spaceReconciled['revision']);
    }

    public function testMysqlCollationIsBinaryAndCaseDistinctActorsRouteIndependently(): void
    {
        // 1) Verify AgentRoutesSchema applies utf8mb4_0900_bin to bot_id and opaque keys on MySQL.
        $mysql = new MySqlConnection(
            static function (): PDO {
                throw new LogicException('Offline MySQL grammar inspection only.');
            },
            'chatom',
            '',
            ['driver' => 'mysql'],
        );
        $mysql->useDefaultSchemaGrammar();
        $capturedColumns = [];
        $writer = new class($mysql, $capturedColumns) implements SchemaWriter
        {
            /** @param array<string, array<string, ?string>> $captured */
            public function __construct(private Connection $connection, private array &$captured) {}

            public function connection(): Connection
            {
                return $this->connection;
            }

            public function create(string $table, Closure $define): void
            {
                $blueprint = new Blueprint($this->connection, $table);
                $define($blueprint);
                foreach ($blueprint->getColumns() as $column) {
                    $name = (string) $column->get('name');
                    $collation = $column->get('collation');
                    $this->captured[$table][$name] = is_string($collation) ? $collation : null;
                }
            }

            public function alter(string $table, Closure $define): void {}

            public function drop(string $table): void {}

            public function createObject(SchemaObject $object): void {}

            public function dropObject(SchemaObject $object): void {}

            public function backfill(Closure $work): void {}
        };

        $step = new AgentRoutesSchema;
        $mysqlSpace = new SchemaSpace(
            id: 'default',
            isDefault: true,
            connection: 'mysql',
            connectionPrefix: '',
            idStrategy: IdStrategy::Uuid7,
            tablePrefix: 'sp1',
        );
        $mysqlSchema = SpaceSchemaFactory::make(
            space: $mysqlSpace,
            component: $step->id(),
            owned: $step->tables(),
            referenceable: $step->tables(),
            writer: $writer,
            step: AgentRoutesSchema::STEP_ID,
        );
        $step->up($mysqlSchema);

        self::assertSame('utf8mb4_0900_bin', $capturedColumns['sp1_agent_routes']['bot_id'] ?? null);
        self::assertSame('utf8mb4_0900_bin', $capturedColumns['sp1_agent_routes']['channel_id'] ?? null);
        self::assertSame('utf8mb4_0900_bin', $capturedColumns['sp1_agent_capture_bindings']['bot_id'] ?? null);
        self::assertSame('utf8mb4_0900_bin', $capturedColumns['sp1_agent_capture_bindings']['channel_id'] ?? null);
        self::assertSame('utf8mb4_0900_bin', $capturedColumns['sp1_agent_capture_bindings']['message_id'] ?? null);
        self::assertSame('utf8mb4_0900_bin', $capturedColumns['sp1_agent_capture_bindings']['policy_revision'] ?? null);
        self::assertSame('utf8mb4_0900_bin', $capturedColumns['sp1_agentools_delivery_receipts']['client_message_id'] ?? null);
        self::assertSame('utf8mb4_0900_bin', $capturedColumns['sp1_channel_events']['channel_id'] ?? null);

        // 2) Case-distinct actors `SupportA` and `supporta` coexist on the same channel without colliding.
        $env = $this->makeSpaceEnvironment(tablePrefix: 'sp1');
        $spaceId = SpaceId::from('default');
        $guard = AgentRouteGuard::forSpace(
            transactions: $env['transactions'],
            spaces: $env['spaces'],
            actors: $env['actors'],
            scope: $env['scope'],
        );

        $guard->assign('SupportA', self::CHANNEL_ID, AgentRouteGuard::ROUTE_OUTBOX, $spaceId);
        $guard->assign('supporta', self::CHANNEL_ID, AgentRouteGuard::ROUTE_CAPTURE, $spaceId);

        self::assertTrue($guard->allowsOutbox('SupportA', self::CHANNEL_ID, $spaceId));
        self::assertFalse($guard->allowsCapture('SupportA', self::CHANNEL_ID, $spaceId));
        self::assertTrue($guard->allowsCapture('supporta', self::CHANNEL_ID, $spaceId));
        self::assertFalse($guard->allowsOutbox('supporta', self::CHANNEL_ID, $spaceId));
    }

    public function testStandalonePdoFailedCommitUnderSilentModePreventsDestinationSendAndDuplicates(): void
    {
        $env = $this->makeSpaceEnvironment(tablePrefix: 'sp1');
        $spaceId = SpaceId::from('default');
        $human = ActorRef::of(ActorRef::USER, '00000000-0000-4000-8000-000000000001');
        $ch1 = self::CHANNEL_ID;
        $ch2 = '00000000-0000-4000-8000-000000000099';
        $ch2MessageUuid = '00000000-0000-4000-8000-000000000222';
        $snapshotCh1 = $this->makeMessageSnapshot(self::MESSAGE_UUID, $human, $ch1);
        $snapshotCh2 = $this->makeMessageSnapshot($ch2MessageUuid, $human, $ch2);
        $this->seedOpenSource($env, $snapshotCh1);
        $this->seedOpenSource($env, $snapshotCh2);
        $access = $this->makeBridgeAccess($env, $snapshotCh1, $snapshotCh2);
        $ownerGate = new class implements OwnerDeliveryGate
        {
            public function assertCurrent(DeliveryIntent $intent, string $fence): void {}
        };
        $compositeMessages = $this->makeCompositeUniqueMessagesStore();

        // Standalone SQLite PDO configured with ERRMODE_SILENT and a deferred FK constraint
        // that deterministically fails COMMIT on the receipt table.
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('CREATE TABLE receipt_commit_gate (id TEXT PRIMARY KEY)');
        $pdo->exec(<<<'SQL'
CREATE TABLE agentools_delivery_receipts (
    client_message_id TEXT NOT NULL PRIMARY KEY,
    payload_hash TEXT NOT NULL,
    state TEXT NOT NULL CHECK (state IN ('claimed', 'committed')),
    space_id TEXT NOT NULL REFERENCES receipt_commit_gate(id) DEFERRABLE INITIALLY DEFERRED,
    channel_id TEXT NOT NULL,
    message_id TEXT NULL,
    revision INTEGER NULL
)
SQL);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);

        $publisher = new TextResponsePublisher(OutgoingDelivery::fromPdo($compositeMessages, $ownerGate, $access, $pdo));
        $response = ResponseIdentity::fromArray([
            'assistant_ref' => self::BOT_ID,
            'session_ref' => 'session-silent-1',
            'turn_ref' => 'turn-silent-1',
            'response_version' => 1,
            'state' => 'final',
            'supersedes' => null,
        ]);

        // 1) Deferred FK fails at COMMIT under PDO::ERRMODE_SILENT -> MUST reject BEFORE Messages::send() and rollback cleanly.
        $failedCommit = false;
        try {
            $publisher->publishText(
                deliveryId: 'delivery-silent-commit-fail',
                tenant: null,
                space: $spaceId,
                destination: ChannelId::from($ch1),
                responseRef: 'resp-silent-1',
                response: $response,
                body: 'Should never send when claim commit fails',
                input: $this->makeIncomingInput($spaceId, $ch1, self::MESSAGE_UUID),
                policyRevision: 'policy-v1',
                fence: 'fence-silent-1',
            );
        } catch (BridgeFailure $failure) {
            $failedCommit = $failure->reason === 'RECEIPT_STORE_FAILED';
        }

        self::assertTrue($failedCommit, 'Failed claim COMMIT under ERRMODE_SILENT must throw RECEIPT_STORE_FAILED.');
        self::assertSame(0, $compositeMessages->sendCalls, 'Zero destination sends permitted when claim commit fails.');
        self::assertCount(0, $compositeMessages->stored);
        self::assertFalse($pdo->inTransaction(), 'Failed claim transaction must be cleanly rolled back.');

        // 2) Satisfy the deferred FK so COMMIT succeeds; subsequent cross-channel conflict with same delivery_id is blocked.
        self::assertNotFalse($pdo->exec("INSERT INTO receipt_commit_gate (id) VALUES ('default')"));
        $created = $publisher->publishText(
            deliveryId: 'delivery-silent-commit-fail',
            tenant: null,
            space: $spaceId,
            destination: ChannelId::from($ch1),
            responseRef: 'resp-silent-1',
            response: $response,
            body: 'Clean publish after gate restored',
            input: $this->makeIncomingInput($spaceId, $ch1, self::MESSAGE_UUID),
            policyRevision: 'policy-v1',
            fence: 'fence-silent-1',
        );
        self::assertSame(ReceiptCode::Created, $created['receipt']);
        self::assertSame(1, $compositeMessages->sendCalls);
        self::assertCount(1, $compositeMessages->stored);

        $crossChannelBlocked = false;
        try {
            $publisher->publishText(
                deliveryId: 'delivery-silent-commit-fail',
                tenant: null,
                space: $spaceId,
                destination: ChannelId::from($ch2),
                responseRef: 'resp-silent-2',
                response: $response,
                body: 'Conflicting channel publish',
                input: $this->makeIncomingInput($spaceId, $ch2, $ch2MessageUuid),
                policyRevision: 'policy-v1',
                fence: 'fence-silent-1',
            );
        } catch (BridgeFailure $failure) {
            $crossChannelBlocked = $failure->reason === 'DELIVERY_PAYLOAD_CONFLICT';
        }
        self::assertTrue($crossChannelBlocked);
        self::assertSame(1, $compositeMessages->sendCalls);
        self::assertCount(1, $compositeMessages->stored);
    }

    public function testLegacyV1LostAckReusesPreviouslyCommittedBaseFormatTurnAndReceipt(): void
    {
        $env = $this->makeSpaceEnvironment(tablePrefix: 'sp1');
        $spaceId = SpaceId::from('default');
        $human = ActorRef::of(ActorRef::USER, '00000000-0000-4000-8000-000000000001');
        $snapshot = $this->makeMessageSnapshot(self::MESSAGE_UUID, $human);
        $this->seedOpenSource($env, $snapshot);
        $bridgeAccess = $this->makeBridgeAccess($env, $snapshot);
        $messageReader = ($env['messageReader'])($snapshot);
        $guard = AgentRouteGuard::forSpace(
            transactions: $env['transactions'],
            spaces: $env['spaces'],
            actors: $env['actors'],
            scope: $env['scope'],
            inbox: $env['inbox'],
            selection: $env['selection'],
            messages: $messageReader,
            lifecycle: $env['lifecycle'],
            access: $bridgeAccess,
        );

        // Actual base-format (eb6141bc) v1 envelope payload, key, and hash.
        $legacyEventId = 'evt-legacy-lost-ack-001';
        $legacyPayload = [
            'version' => 1,
            'tenant' => null,
            'origin' => 'default',
            'space' => 'default',
            'event_id' => $legacyEventId,
            'family' => 'message.created',
            'source' => ['owner' => 'chatom', 'id' => self::MESSAGE_UUID, 'channel_id' => self::CHANNEL_ID],
            'revision' => 1,
            'assistant' => self::BOT_ID,
            'destination_revision' => 'policy-v1',
            'audience_policy' => 'agentools.initial-text.v1',
        ];
        $baseLegacyKey = \AgenTools\Chatom\Bridge\BridgeKeys::hash([
            'v' => 1,
            'tenant' => \AgenTools\Chatom\Bridge\BridgeKeys::tenant(null),
            'origin' => 'default',
            'event' => $legacyEventId,
            'assistant' => self::BOT_ID,
        ]);
        $baseLegacyHash = \AgenTools\Chatom\Bridge\BridgeKeys::hash($legacyPayload);

        $decodedV1 = IncomingInput::fromArray($legacyPayload);
        self::assertSame(self::MESSAGE_UUID, $decodedV1->triggerKey());
        self::assertSame($baseLegacyKey, $decodedV1->legacyKey());
        self::assertSame($baseLegacyHash, $decodedV1->legacyHash());
        self::assertNotSame($baseLegacyKey, $decodedV1->key());
        self::assertNotSame($baseLegacyHash, $decodedV1->hash());

        // Seed the owner inbox DB as if an old pre-P0.3 worker committed the Turn and then lost the ack!
        $seed = $env['pdo']->prepare(
            'INSERT INTO agt_turns (source_key, payload_hash, bot_id, conversation_key, trigger_key)'
            .' VALUES (:source_key, :payload_hash, :bot_id, :conversation_key, :trigger_key)',
        );
        $seed->execute([
            ':source_key' => $baseLegacyKey,
            ':payload_hash' => $baseLegacyHash,
            ':bot_id' => self::BOT_ID,
            ':conversation_key' => self::CHANNEL_ID,
            ':trigger_key' => self::MESSAGE_UUID,
        ]);
        $originalTurnId = (int) $env['pdo']->lastInsertId();

        $acceptCalls = 0;
        $matchedLookupTurn = null;
        $trackingReconcilingInbox = new class($env['inbox'], $acceptCalls, $matchedLookupTurn) implements IncomingInbox
        {
            public function __construct(
                private object $inner,
                private int &$acceptCalls,
                private ?string &$matchedLookupTurn,
            ) {}

            public function findLegacyAcceptance(IncomingInput $input): ?InboxAcceptance
            {
                /** @var ?InboxAcceptance $found */
                $found = $this->inner->findLegacyAcceptance($input);
                if ($found instanceof InboxAcceptance) {
                    $this->matchedLookupTurn = $found->turnRef;
                }

                return $found;
            }

            public function accept(IncomingInput $input): InboxAcceptance
            {
                $this->acceptCalls++;

                return $this->inner->accept($input);
            }
        };

        // 1) Resolve IncomingDelivery through the actual TranscriptServiceProvider WITHOUT any manually supplied lookup closure!
        $app = new Application;
        $provider = new TranscriptServiceProvider($app);
        $provider->register();
        $app->instance(IncomingInbox::class, $trackingReconcilingInbox);
        $app->instance(BridgeAccess::class, $bridgeAccess);
        $app->instance(MessageSnapshotReader::class, $messageReader);
        $app->instance(ActorDirectory::class, $env['actors']);
        $app->instance(AgentRouteGuard::class, $guard);

        /** @var IncomingDelivery $handler */
        $handler = $app->make(IncomingDelivery::class);
        $legacyRecord = new DeliveryRecord(
            deliveryId: DeliveryId::from('01945c00-0000-7000-8000-000000002001'),
            source: DeliverySource::event($legacyEventId),
            sourceEventId: $legacyEventId,
            space: $spaceId,
            key: IncomingConsumer::KEY,
            destinationKey: $baseLegacyKey,
            version: 1,
            attempt: 2,
            payload: $legacyPayload,
            scope: [],
        );

        $result = $handler->deliver($legacyRecord);
        self::assertSame('succeeded', $result->outcome->value);
        self::assertSame('turn-'.$originalTurnId, $matchedLookupTurn);
        self::assertSame(0, $acceptCalls, 'Reconciled legacy receipt must reuse original Turn without creating a second owner admission.');
        self::assertSame(1, (int) $env['pdo']->query('SELECT COUNT(*) FROM agt_turns')->fetchColumn());
        self::assertSame($baseLegacyKey, (string) $env['pdo']->query('SELECT source_key FROM agt_turns LIMIT 1')->fetchColumn());

        // 2) Mutated v1 payload sharing the same legacyKey must fail with INPUT_PAYLOAD_CONFLICT.
        $mutatedPayload = [...$legacyPayload, 'destination_revision' => 'policy-v2'];
        $mutatedRecord = new DeliveryRecord(
            deliveryId: DeliveryId::from('01945c00-0000-7000-8000-000000002002'),
            source: DeliverySource::event($legacyEventId),
            sourceEventId: $legacyEventId,
            space: $spaceId,
            key: IncomingConsumer::KEY,
            destinationKey: $baseLegacyKey,
            version: 1,
            attempt: 2,
            payload: $mutatedPayload,
            scope: [],
        );
        $mutatedResult = $handler->deliver($mutatedRecord);
        self::assertSame('permanent_failure', $mutatedResult->outcome->value);
        self::assertSame('INPUT_PAYLOAD_CONFLICT', $mutatedResult->errorCode);

        // 3) Source-key-only owner inbox WITHOUT legacy reconciliation capability MUST fail closed (retryable)
        // instead of creating a duplicate second acceptance row or permanently failing with INPUT_PAYLOAD_CONFLICT.
        $sourceKeyOnlyPdo = new PDO('sqlite::memory:');
        $sourceKeyOnlyPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $sourceKeyOnlyPdo->exec('CREATE TABLE owner_acceptances (turn_id INTEGER PRIMARY KEY AUTOINCREMENT, source_key TEXT NOT NULL UNIQUE, payload_hash TEXT NOT NULL)');
        $sourceKeyOnlyPdo->prepare('INSERT INTO owner_acceptances (source_key, payload_hash) VALUES (:k, :h)')
            ->execute([':k' => $baseLegacyKey, ':h' => $baseLegacyHash]);
        $legacySourceOnlyTurnId = (int) $sourceKeyOnlyPdo->lastInsertId();

        $nonReconcilingInbox = new class($sourceKeyOnlyPdo) implements IncomingInbox
        {
            public function __construct(private PDO $pdo) {}

            public function accept(IncomingInput $input): InboxAcceptance
            {
                $this->pdo->prepare('INSERT OR IGNORE INTO owner_acceptances (source_key, payload_hash) VALUES (:k, :h)')
                    ->execute([':k' => $input->key(), ':h' => $input->hash()]);
                $stmt = $this->pdo->prepare('SELECT turn_id, payload_hash FROM owner_acceptances WHERE source_key = :k LIMIT 1');
                $stmt->execute([':k' => $input->key()]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if (! is_array($row) || ! hash_equals((string) $row['payload_hash'], $input->hash())) {
                    throw new BridgeFailure('INPUT_PAYLOAD_CONFLICT');
                }

                return new InboxAcceptance($input->key(), $input->hash(), $input->key(), 'turn-'.$row['turn_id']);
            }
        };

        $unwiredApp = new Application;
        (new TranscriptServiceProvider($unwiredApp))->register();
        $unwiredApp->instance(IncomingInbox::class, $nonReconcilingInbox);
        $unwiredApp->instance(BridgeAccess::class, $bridgeAccess);
        $unwiredApp->instance(MessageSnapshotReader::class, $messageReader);
        $unwiredApp->instance(ActorDirectory::class, $env['actors']);
        $unwiredApp->instance(AgentRouteGuard::class, $guard);

        /** @var IncomingDelivery $unwiredHandler */
        $unwiredHandler = $unwiredApp->make(IncomingDelivery::class);
        $reconciliationMissingThrown = false;
        try {
            $unwiredHandler->deliver($legacyRecord);
        } catch (BridgeFailure $failure) {
            $reconciliationMissingThrown = $failure->reason === 'LEGACY_RECEIPT_RECONCILIATION_UNAVAILABLE';
        }
        self::assertTrue($reconciliationMissingThrown, 'Missing legacy reconciliation capability must fail closed as retryable rather than creating a duplicate row.');
        self::assertSame(1, (int) $sourceKeyOnlyPdo->query('SELECT COUNT(*) FROM owner_acceptances')->fetchColumn());

        // 4) Wiring the container reconciler binding enables provider-resolved IncomingDelivery to recover the original Turn.
        $recoveredTurnRef = null;
        $unwiredApp->instance(
            IncomingDelivery::LEGACY_RECONCILER_BINDING,
            static function (IncomingInput $input) use ($sourceKeyOnlyPdo, &$recoveredTurnRef): ?InboxAcceptance {
                $stmt = $sourceKeyOnlyPdo->prepare('SELECT turn_id, source_key, payload_hash FROM owner_acceptances WHERE source_key = :k LIMIT 1');
                $stmt->execute([':k' => $input->legacyKey()]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if (! is_array($row)) {
                    return null;
                }
                $recoveredTurnRef = 'turn-'.$row['turn_id'];

                return new InboxAcceptance((string) $row['source_key'], (string) $row['payload_hash'], (string) $row['source_key'], $recoveredTurnRef);
            },
        );
        /** @var IncomingDelivery $wiredHandler */
        $wiredHandler = $unwiredApp->make(IncomingDelivery::class);
        self::assertSame('succeeded', $wiredHandler->deliver($legacyRecord)->outcome->value);
        self::assertSame('turn-'.$legacySourceOnlyTurnId, $recoveredTurnRef);
        self::assertSame(1, (int) $sourceKeyOnlyPdo->query('SELECT COUNT(*) FROM owner_acceptances')->fetchColumn());

        // 5) Current v2 admissions continue using canonical UUID-based trigger identity even without legacy reconciliation.
        $v2MessageUuid = '00000000-0000-4000-8000-000000000909';
        $v2Snapshot = $this->makeMessageSnapshot($v2MessageUuid, $human);
        $this->seedOpenSource($env, $v2Snapshot);
        $v2Access = $this->makeBridgeAccess($env, $v2Snapshot);
        $v2Reader = ($env['messageReader'])($v2Snapshot);
        $v2App = new Application;
        (new TranscriptServiceProvider($v2App))->register();
        $v2App->instance(IncomingInbox::class, $nonReconcilingInbox);
        $v2App->instance(BridgeAccess::class, $v2Access);
        $v2App->instance(MessageSnapshotReader::class, $v2Reader);
        $v2App->instance(ActorDirectory::class, $env['actors']);
        $v2App->instance(AgentRouteGuard::class, $guard);

        $v2Input = new IncomingInput(
            tenant: null,
            origin: $spaceId,
            space: $spaceId,
            eventId: 'evt-current-v2-001',
            family: 'message.created',
            source: SourceReference::fromArray(['owner' => 'chatom', 'id' => $v2MessageUuid, 'channel_id' => self::CHANNEL_ID]),
            revision: 1,
            target: new IncomingTarget(self::BOT_ID, 'policy-v1'),
            triggerKey: $v2MessageUuid,
            version: IncomingInput::VERSION_CURRENT,
        );
        $v2Record = new DeliveryRecord(
            deliveryId: DeliveryId::from('01945c00-0000-7000-8000-000000002009'),
            source: DeliverySource::event('evt-current-v2-001'),
            sourceEventId: 'evt-current-v2-001',
            space: $spaceId,
            key: IncomingConsumer::KEY,
            destinationKey: $v2Input->transportKey(),
            version: IncomingInput::VERSION_CURRENT,
            attempt: 1,
            payload: $v2Input->toArray(),
            scope: [],
        );
        /** @var IncomingDelivery $v2Handler */
        $v2Handler = $v2App->make(IncomingDelivery::class);
        self::assertSame('succeeded', $v2Handler->deliver($v2Record)->outcome->value);
        self::assertSame(2, (int) $sourceKeyOnlyPdo->query('SELECT COUNT(*) FROM owner_acceptances')->fetchColumn());
    }

    public function testRollingDeployV1DualOrderingsAndAtomicReservationConvergeToSingleTurn(): void
    {
        $env = $this->makeSpaceEnvironment(tablePrefix: 'sp1');
        $spaceId = SpaceId::from('default');
        $human = ActorRef::of(ActorRef::USER, '00000000-0000-4000-8000-000000000001');
        $snapshot = $this->makeMessageSnapshot(self::MESSAGE_UUID, $human);
        $this->seedOpenSource($env, $snapshot);
        $bridgeAccess = $this->makeBridgeAccess($env, $snapshot);
        $messageReader = ($env['messageReader'])($snapshot);
        $guard = AgentRouteGuard::forSpace(
            transactions: $env['transactions'],
            spaces: $env['spaces'],
            actors: $env['actors'],
            scope: $env['scope'],
            inbox: $env['inbox'],
            selection: $env['selection'],
            messages: $messageReader,
            lifecycle: $env['lifecycle'],
            access: $bridgeAccess,
        );

        $legacyEventId = 'evt-rolling-dual-001';
        $legacyPayload = [
            'version' => 1,
            'tenant' => null,
            'origin' => 'default',
            'space' => 'default',
            'event_id' => $legacyEventId,
            'family' => 'message.created',
            'source' => ['owner' => 'chatom', 'id' => self::MESSAGE_UUID, 'channel_id' => self::CHANNEL_ID],
            'revision' => 1,
            'assistant' => self::BOT_ID,
            'destination_revision' => 'policy-v1',
            'audience_policy' => 'agentools.initial-text.v1',
        ];
        $decodedV1 = IncomingInput::fromArray($legacyPayload);
        $baseLegacyKey = $decodedV1->legacyKey();
        $baseLegacyHash = $decodedV1->legacyHash();
        $legacyRecord = new DeliveryRecord(
            deliveryId: DeliveryId::from('01945c00-0000-7000-8000-000000002301'),
            source: DeliverySource::event($legacyEventId),
            sourceEventId: $legacyEventId,
            space: $spaceId,
            key: IncomingConsumer::KEY,
            destinationKey: $baseLegacyKey,
            version: 1,
            attempt: 1,
            payload: $legacyPayload,
            scope: [],
        );

        // --- Part A: Source-key-only owner DB (no atomic dual-key reservation) ---
        // Exact pre-P0.3 base worker closure: commits (legacyKey, legacyHash) into owner_acceptances.
        $newSourceKeyOnlyDb = static function (): PDO {
            $pdo = new PDO('sqlite::memory:');
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->exec('CREATE TABLE owner_acceptances (turn_id INTEGER PRIMARY KEY AUTOINCREMENT, source_key TEXT NOT NULL UNIQUE, payload_hash TEXT NOT NULL)');

            return $pdo;
        };
        $runBaseWorkerOnSourceKeyOnly = static function (PDO $pdo, string $key, string $hash): int {
            $pdo->prepare('INSERT OR IGNORE INTO owner_acceptances (source_key, payload_hash) VALUES (:k, :h)')
                ->execute([':k' => $key, ':h' => $hash]);
            $stmt = $pdo->prepare('SELECT turn_id, payload_hash FROM owner_acceptances WHERE source_key = :k LIMIT 1');
            $stmt->execute([':k' => $key]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            self::assertIsArray($row);
            self::assertTrue(hash_equals($hash, (string) $row['payload_hash']));

            return (int) $row['turn_id'];
        };
        $makeSourceKeyOnlyInbox = static fn (PDO $pdo): IncomingInbox => new class($pdo) implements IncomingInbox
        {
            public function __construct(private PDO $pdo) {}

            public function accept(IncomingInput $input): InboxAcceptance
            {
                $this->pdo->prepare('INSERT OR IGNORE INTO owner_acceptances (source_key, payload_hash) VALUES (:k, :h)')
                    ->execute([':k' => $input->key(), ':h' => $input->hash()]);
                $stmt = $this->pdo->prepare('SELECT turn_id, payload_hash FROM owner_acceptances WHERE source_key = :k LIMIT 1');
                $stmt->execute([':k' => $input->key()]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if (! is_array($row) || ! hash_equals((string) $row['payload_hash'], $input->hash())) {
                    throw new BridgeFailure('INPUT_PAYLOAD_CONFLICT');
                }

                return new InboxAcceptance($input->key(), $input->hash(), $input->key(), 'turn-'.$row['turn_id']);
            }
        };
        $makeSourceKeyOnlyLookup = static fn (PDO $pdo): Closure => static function (IncomingInput $input) use ($pdo): ?InboxAcceptance {
            $stmt = $pdo->prepare('SELECT turn_id, source_key, payload_hash FROM owner_acceptances WHERE source_key = :k LIMIT 1');
            $stmt->execute([':k' => $input->legacyKey()]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (! is_array($row)) {
                return null;
            }

            return new InboxAcceptance((string) $row['source_key'], (string) $row['payload_hash'], (string) $row['source_key'], 'turn-'.$row['turn_id']);
        };

        // Ordering A1: Candidate runs FIRST (unfenced rolling deploy), then Base worker retries the same v1 delivery.
        $pdoA1 = $newSourceKeyOnlyDb();
        $appA1 = new Application;
        (new TranscriptServiceProvider($appA1))->register();
        $appA1->instance(IncomingInbox::class, $makeSourceKeyOnlyInbox($pdoA1));
        $appA1->instance(IncomingDelivery::LEGACY_RECONCILER_BINDING, $makeSourceKeyOnlyLookup($pdoA1));
        $appA1->instance(BridgeAccess::class, $bridgeAccess);
        $appA1->instance(MessageSnapshotReader::class, $messageReader);
        $appA1->instance(ActorDirectory::class, $env['actors']);
        $appA1->instance(AgentRouteGuard::class, $guard);
        /** @var IncomingDelivery $handlerA1 */
        $handlerA1 = $appA1->make(IncomingDelivery::class);

        $deferredReasonA1 = null;
        try {
            $handlerA1->deliver($legacyRecord);
        } catch (BridgeFailure $failure) {
            $deferredReasonA1 = $failure->reason;
        }
        self::assertSame('LEGACY_WRITERS_NOT_FENCED', $deferredReasonA1);
        self::assertSame(0, (int) $pdoA1->query('SELECT COUNT(*) FROM owner_acceptances')->fetchColumn());

        // Old base worker delivers the same v1 record -> creates 1 Turn; candidate retry reconciles that exact 1 Turn.
        $baseTurnA1 = $runBaseWorkerOnSourceKeyOnly($pdoA1, $baseLegacyKey, $baseLegacyHash);
        self::assertGreaterThan(0, $baseTurnA1);
        self::assertSame('succeeded', $handlerA1->deliver($legacyRecord)->outcome->value);
        self::assertSame(1, (int) $pdoA1->query('SELECT COUNT(*) FROM owner_acceptances')->fetchColumn());

        // Ordering A2: Base worker commits BETWEEN Candidate's authoritative miss lookup and admission!
        $pdoA2 = $newSourceKeyOnlyDb();
        $baseCommittedDuringLookup = false;
        $racyLookup = static function (IncomingInput $input) use ($pdoA2, $makeSourceKeyOnlyLookup, $runBaseWorkerOnSourceKeyOnly, $baseLegacyKey, $baseLegacyHash, &$baseCommittedDuringLookup): ?InboxAcceptance {
            $result = $makeSourceKeyOnlyLookup($pdoA2)($input);
            if ($result === null && ! $baseCommittedDuringLookup) {
                // Simulate concurrent old worker committing legacyKey immediately after lookup returned miss!
                $baseCommittedDuringLookup = true;
                $runBaseWorkerOnSourceKeyOnly($pdoA2, $baseLegacyKey, $baseLegacyHash);
            }

            return $result;
        };
        $appA2 = new Application;
        (new TranscriptServiceProvider($appA2))->register();
        $appA2->instance(IncomingInbox::class, $makeSourceKeyOnlyInbox($pdoA2));
        $appA2->instance(IncomingDelivery::LEGACY_RECONCILER_BINDING, $racyLookup);
        $appA2->instance(BridgeAccess::class, $bridgeAccess);
        $appA2->instance(MessageSnapshotReader::class, $messageReader);
        $appA2->instance(ActorDirectory::class, $env['actors']);
        $appA2->instance(AgentRouteGuard::class, $guard);
        /** @var IncomingDelivery $handlerA2 */
        $handlerA2 = $appA2->make(IncomingDelivery::class);

        $deferredReasonA2 = null;
        try {
            $handlerA2->deliver($legacyRecord);
        } catch (BridgeFailure $failure) {
            $deferredReasonA2 = $failure->reason;
        }
        self::assertTrue($baseCommittedDuringLookup);
        self::assertSame('LEGACY_WRITERS_NOT_FENCED', $deferredReasonA2);
        self::assertSame(1, (int) $pdoA2->query('SELECT COUNT(*) FROM owner_acceptances')->fetchColumn());
        // Next candidate retry sees the committed legacy row and converges on that exact 1 Turn.
        self::assertSame('succeeded', $handlerA2->deliver($legacyRecord)->outcome->value);
        self::assertSame(1, (int) $pdoA2->query('SELECT COUNT(*) FROM owner_acceptances')->fetchColumn());

        // Ordering A3: Once legacy writers are explicitly fenced (no old workers active), uncommitted v1 admits canonically.
        $pdoA3 = $newSourceKeyOnlyDb();
        $appA3 = new Application;
        (new TranscriptServiceProvider($appA3))->register();
        $appA3->instance(IncomingInbox::class, $makeSourceKeyOnlyInbox($pdoA3));
        $appA3->instance(IncomingDelivery::LEGACY_RECONCILER_BINDING, $makeSourceKeyOnlyLookup($pdoA3));
        $appA3->instance(IncomingDelivery::LEGACY_WRITERS_FENCED_BINDING, true);
        $appA3->instance(BridgeAccess::class, $bridgeAccess);
        $appA3->instance(MessageSnapshotReader::class, $messageReader);
        $appA3->instance(ActorDirectory::class, $env['actors']);
        $appA3->instance(AgentRouteGuard::class, $guard);
        /** @var IncomingDelivery $handlerA3 */
        $handlerA3 = $appA3->make(IncomingDelivery::class);
        self::assertSame('succeeded', $handlerA3->deliver($legacyRecord)->outcome->value);
        self::assertSame('succeeded', $handlerA3->deliver($legacyRecord)->outcome->value);
        self::assertSame(1, (int) $pdoA3->query('SELECT COUNT(*) FROM owner_acceptances')->fetchColumn());
        self::assertSame($decodedV1->key(), (string) $pdoA3->query('SELECT source_key FROM owner_acceptances LIMIT 1')->fetchColumn());

        // --- Part B: Atomic dual-key owner DB (`acceptLegacyV1`) reserving BOTH legacyKey and canonicalKey ---
        // Even while legacyWritersFenced is FALSE (old workers still active), both orderings converge to 1 Turn!
        $sqliteFile = tempnam(sys_get_temp_dir(), 'chatom-p03-r6-dual-');
        self::assertIsString($sqliteFile);
        try {
            $pdoB1 = new PDO('sqlite:'.$sqliteFile);
            $pdoB1->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdoB1->exec('PRAGMA busy_timeout = 5000');
            $pdoB1->exec('CREATE TABLE owner_turns (turn_id INTEGER PRIMARY KEY AUTOINCREMENT, trigger_key TEXT NOT NULL)');
            $pdoB1->exec('CREATE TABLE owner_source_keys (source_key TEXT PRIMARY KEY, turn_id INTEGER NOT NULL REFERENCES owner_turns(turn_id), payload_hash TEXT NOT NULL)');

            // Independent connection simulating an old base worker writing/reading legacyKey in owner_source_keys.
            $pdoB2 = new PDO('sqlite:'.$sqliteFile);
            $pdoB2->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdoB2->exec('PRAGMA busy_timeout = 5000');

            $runBaseWorkerOnAtomicDb = static function (PDO $pdo, string $key, string $hash): int {
                $pdo->exec('BEGIN IMMEDIATE');
                try {
                    $stmt = $pdo->prepare('SELECT turn_id, payload_hash FROM owner_source_keys WHERE source_key = :k LIMIT 1');
                    $stmt->execute([':k' => $key]);
                    $row = $stmt->fetch(PDO::FETCH_ASSOC);
                    if (is_array($row)) {
                        self::assertTrue(hash_equals($hash, (string) $row['payload_hash']));
                        $pdo->exec('COMMIT');

                        return (int) $row['turn_id'];
                    }
                    $pdo->prepare('INSERT INTO owner_turns (trigger_key) VALUES (:t)')->execute([':t' => $key]);
                    $turnId = (int) $pdo->lastInsertId();
                    $pdo->prepare('INSERT INTO owner_source_keys (source_key, turn_id, payload_hash) VALUES (:k, :t, :h)')
                        ->execute([':k' => $key, ':t' => $turnId, ':h' => $hash]);
                    $pdo->exec('COMMIT');

                    return $turnId;
                } catch (\Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->exec('ROLLBACK');
                    }

                    throw $e;
                }
            };

            $atomicDualKeyInbox = new class($pdoB1) implements IncomingInbox
            {
                public function __construct(private PDO $pdo) {}

                public function acceptLegacyV1(IncomingInput $input): InboxAcceptance
                {
                    $this->pdo->exec('BEGIN IMMEDIATE');
                    try {
                        $lookup = $this->pdo->prepare('SELECT turn_id, source_key, payload_hash FROM owner_source_keys WHERE source_key = :k LIMIT 1');

                        $lookup->execute([':k' => $input->legacyKey()]);
                        $legacyRow = $lookup->fetch(PDO::FETCH_ASSOC);
                        if (is_array($legacyRow)) {
                            if (! hash_equals($input->legacyHash(), (string) $legacyRow['payload_hash'])) {
                                throw new BridgeFailure('INPUT_PAYLOAD_CONFLICT');
                            }
                            $lookup->execute([':k' => $input->key()]);
                            $canonAlias = $lookup->fetch(PDO::FETCH_ASSOC);
                            if (is_array($canonAlias)) {
                                if ((int) $canonAlias['turn_id'] !== (int) $legacyRow['turn_id']
                                    || ! hash_equals($input->hash(), (string) $canonAlias['payload_hash'])) {
                                    throw new BridgeFailure('INPUT_PAYLOAD_CONFLICT');
                                }
                            } else {
                                $this->pdo->prepare('INSERT INTO owner_source_keys (source_key, turn_id, payload_hash) VALUES (:k, :t, :h)')
                                    ->execute([':k' => $input->key(), ':t' => (int) $legacyRow['turn_id'], ':h' => $input->hash()]);
                            }
                            $this->pdo->exec('COMMIT');

                            return new InboxAcceptance($input->legacyKey(), $input->legacyHash(), $input->legacyKey(), 'turn-'.$legacyRow['turn_id']);
                        }

                        $lookup->execute([':k' => $input->key()]);
                        $canonRow = $lookup->fetch(PDO::FETCH_ASSOC);
                        if (is_array($canonRow)) {
                            if (! hash_equals($input->hash(), (string) $canonRow['payload_hash'])) {
                                throw new BridgeFailure('INPUT_PAYLOAD_CONFLICT');
                            }
                            $this->pdo->prepare('INSERT INTO owner_source_keys (source_key, turn_id, payload_hash) VALUES (:k, :t, :h)')
                                ->execute([':k' => $input->legacyKey(), ':t' => (int) $canonRow['turn_id'], ':h' => $input->legacyHash()]);
                            $this->pdo->exec('COMMIT');

                            return new InboxAcceptance($input->key(), $input->hash(), $input->key(), 'turn-'.$canonRow['turn_id']);
                        }

                        // Atomically create 1 canonical Turn AND reserve BOTH canonicalKey and legacyKey!
                        $this->pdo->prepare('INSERT INTO owner_turns (trigger_key) VALUES (:t)')
                            ->execute([':t' => $input->triggerKey()]);
                        $turnId = (int) $this->pdo->lastInsertId();
                        $insKey = $this->pdo->prepare('INSERT INTO owner_source_keys (source_key, turn_id, payload_hash) VALUES (:k, :t, :h)');
                        $insKey->execute([':k' => $input->key(), ':t' => $turnId, ':h' => $input->hash()]);
                        $insKey->execute([':k' => $input->legacyKey(), ':t' => $turnId, ':h' => $input->legacyHash()]);
                        $this->pdo->exec('COMMIT');

                        return new InboxAcceptance($input->key(), $input->hash(), $input->key(), 'turn-'.$turnId);
                    } catch (\Throwable $e) {
                        if ($this->pdo->inTransaction()) {
                            $this->pdo->exec('ROLLBACK');
                        }

                        throw $e;
                    }
                }

                public function accept(IncomingInput $input): InboxAcceptance
                {
                    $this->pdo->exec('BEGIN IMMEDIATE');
                    try {
                        $lookup = $this->pdo->prepare('SELECT turn_id, payload_hash FROM owner_source_keys WHERE source_key = :k LIMIT 1');
                        $lookup->execute([':k' => $input->key()]);
                        $row = $lookup->fetch(PDO::FETCH_ASSOC);
                        if (is_array($row)) {
                            if (! hash_equals($input->hash(), (string) $row['payload_hash'])) {
                                throw new BridgeFailure('INPUT_PAYLOAD_CONFLICT');
                            }
                            $this->pdo->exec('COMMIT');

                            return new InboxAcceptance($input->key(), $input->hash(), $input->key(), 'turn-'.$row['turn_id']);
                        }

                        $this->pdo->prepare('INSERT INTO owner_turns (trigger_key) VALUES (:t)')
                            ->execute([':t' => $input->triggerKey()]);
                        $turnId = (int) $this->pdo->lastInsertId();
                        $this->pdo->prepare('INSERT INTO owner_source_keys (source_key, turn_id, payload_hash) VALUES (:k, :t, :h)')
                            ->execute([':k' => $input->key(), ':t' => $turnId, ':h' => $input->hash()]);
                        $this->pdo->exec('COMMIT');

                        return new InboxAcceptance($input->key(), $input->hash(), $input->key(), 'turn-'.$turnId);
                    } catch (\Throwable $e) {
                        if ($this->pdo->inTransaction()) {
                            $this->pdo->exec('ROLLBACK');
                        }

                        throw $e;
                    }
                }
            };

            $appB = new Application;
            (new TranscriptServiceProvider($appB))->register();
            $appB->instance(IncomingInbox::class, $atomicDualKeyInbox);
            $appB->instance(BridgeAccess::class, $bridgeAccess);
            $appB->instance(MessageSnapshotReader::class, $messageReader);
            $appB->instance(ActorDirectory::class, $env['actors']);
            $appB->instance(AgentRouteGuard::class, $guard);
            /** @var IncomingDelivery $handlerB */
            $handlerB = $appB->make(IncomingDelivery::class);

            // Ordering B1: Candidate commits canonical Turn FIRST (unfenced), loses ack, then old Base worker retries!
            self::assertSame('succeeded', $handlerB->deliver($legacyRecord)->outcome->value);
            self::assertSame(1, (int) $pdoB1->query('SELECT COUNT(*) FROM owner_turns')->fetchColumn());
            self::assertSame(self::MESSAGE_UUID, (string) $pdoB1->query('SELECT trigger_key FROM owner_turns LIMIT 1')->fetchColumn());

            // Base worker retries the EXACT SAME v1 delivery on independent connection -> hits legacy reservation -> STILL 1 Turn!
            $baseTurnAfterCanon = $runBaseWorkerOnAtomicDb($pdoB2, $baseLegacyKey, $baseLegacyHash);
            self::assertSame(1, $baseTurnAfterCanon);
            self::assertSame(1, (int) $pdoB1->query('SELECT COUNT(*) FROM owner_turns')->fetchColumn());

            // Subsequent v2 delivery for the SAME message UUID also converges onto that exact 1 Turn!
            $v2Input = new IncomingInput(
                tenant: null,
                origin: $spaceId,
                space: $spaceId,
                eventId: 'evt-rolling-v2-same-msg',
                family: 'message.created',
                source: SourceReference::fromArray(['owner' => 'chatom', 'id' => self::MESSAGE_UUID, 'channel_id' => self::CHANNEL_ID]),
                revision: 1,
                target: new IncomingTarget(self::BOT_ID, 'policy-v1'),
                triggerKey: self::MESSAGE_UUID,
                version: IncomingInput::VERSION_CURRENT,
            );
            $v2Record = new DeliveryRecord(
                deliveryId: DeliveryId::from('01945c00-0000-7000-8000-000000002302'),
                source: DeliverySource::event('evt-rolling-v2-same-msg'),
                sourceEventId: 'evt-rolling-v2-same-msg',
                space: $spaceId,
                key: IncomingConsumer::KEY,
                destinationKey: $v2Input->transportKey(),
                version: IncomingInput::VERSION_CURRENT,
                attempt: 1,
                payload: $v2Input->toArray(),
                scope: [],
            );
            self::assertSame('succeeded', $handlerB->deliver($v2Record)->outcome->value);
            self::assertSame(1, (int) $pdoB1->query('SELECT COUNT(*) FROM owner_turns')->fetchColumn());

            // Ordering B2: Base commits v1 FIRST -> Candidate reconciles v1 (reserving canonical alias) -> v2 converges to 1 Turn!
            $pdoB1->exec('DELETE FROM owner_source_keys');
            $pdoB1->exec('DELETE FROM owner_turns');
            $baseFirstTurn = $runBaseWorkerOnAtomicDb($pdoB2, $baseLegacyKey, $baseLegacyHash);
            self::assertSame('succeeded', $handlerB->deliver($legacyRecord)->outcome->value);
            self::assertSame('succeeded', $handlerB->deliver($v2Record)->outcome->value);
            self::assertSame(1, (int) $pdoB1->query('SELECT COUNT(*) FROM owner_turns')->fetchColumn());
            self::assertSame($baseFirstTurn, (int) $pdoB1->query('SELECT turn_id FROM owner_turns LIMIT 1')->fetchColumn());

            // Ordering B3: v2 commits FIRST -> Candidate reconciles v1 (reserving legacy alias) -> Base retry converges to 1 Turn!
            $pdoB1->exec('DELETE FROM owner_source_keys');
            $pdoB1->exec('DELETE FROM owner_turns');
            self::assertSame('succeeded', $handlerB->deliver($v2Record)->outcome->value);
            $v2FirstTurn = (int) $pdoB1->query('SELECT turn_id FROM owner_turns LIMIT 1')->fetchColumn();
            self::assertSame('succeeded', $handlerB->deliver($legacyRecord)->outcome->value);
            $baseRetryTurn = $runBaseWorkerOnAtomicDb($pdoB2, $baseLegacyKey, $baseLegacyHash);
            self::assertSame($v2FirstTurn, $baseRetryTurn);
            self::assertSame(1, (int) $pdoB1->query('SELECT COUNT(*) FROM owner_turns')->fetchColumn());
        } finally {
            @unlink($sqliteFile);
        }
    }

    public function testProviderBoundAuthoritativeLegacyMissWithPostgresInboxAdmitsCanonicallyAndReplays(): void
    {
        $root = dirname(__DIR__, 4);
        $autoloaders = [];
        $psr4Map = [];
        foreach (ClassLoader::getRegisteredLoaders() as $dir => $loader) {
            $autoloadPath = $dir.'/autoload.php';
            if (is_file($autoloadPath)) {
                $autoloaders[] = $autoloadPath;
            }
            foreach ($loader->getPrefixesPsr4() as $prefix => $paths) {
                $psr4Map[$prefix] = array_values(array_unique([...($psr4Map[$prefix] ?? []), ...$paths]));
            }
        }

        // Execute the real TranscriptServiceProvider + 3-argument PostgresInbox + IncomingDelivery inside an
        // isolated PHP subprocess with minimal substitutes for optional AgenToolsPlatform\* dependencies so this
        // regression runs with zero skips in any environment without polluting parent class tables.
        $probeScript = <<<'PHP'
<?php
declare(strict_types=1);

namespace AgenToolsPlatform\Core\Common {
    final readonly class TenantId { public function __construct(public string $value) {} }
    final readonly class SessionId { public function __construct(public TenantId $tenant, public string $value) {} }
    final readonly class InstanceId { public function __construct(public TenantId $tenant, public string $value) {} }
    final readonly class Ref { public function __construct(public TenantId $tenant, public string $value) {} }
    final readonly class PayloadHash { public function __construct(public string $value) {} }
    final readonly class InputPayload { public function __construct(public Ref $inputRef, public PayloadHash $contentHash) {} }
    final readonly class CanonicalHasher {}
    enum ErrorCode: string { case Cancelled = 'cancelled'; case AccessDenied = 'access_denied'; }
    final class ContractViolation extends \RuntimeException { public function __construct(public readonly ErrorCode $errorCode) { parent::__construct($errorCode->value); } }
    final class IntegrityConflict extends \RuntimeException {}
    final readonly class SourceKeyValue { public function __construct(public string $value) {} }
    final readonly class TurnIdValue { public function __construct(public string $value) {} }
    final readonly class SourceIdentity {
        public function __construct(public InstanceId $instance, public string $kind, public string $eventId) {}
        public function key(CanonicalHasher $h): SourceKeyValue { return new SourceKeyValue(hash('sha256', $this->instance->value.'|'.$this->kind.'|'.$this->eventId)); }
        public function payloadHash(InputPayload $payload, CanonicalHasher $h): PayloadHash { return $payload->contentHash; }
    }
    final readonly class AcceptedTurn {
        public function __construct(public SourceKeyValue $sourceKey, public PayloadHash $payloadHash, public TurnIdValue $turnId) {}
        public function replay(SourceIdentity $source, PayloadHash $hash, CanonicalHasher $h): void {
            if ($source->key($h)->value !== $this->sourceKey->value || ! hash_equals($this->payloadHash->value, $hash->value)) {
                throw new IntegrityConflict('mismatch');
            }
        }
    }
}

namespace AgenToolsPlatform\Core\Context {
    final readonly class ContextSnapshot {}
}

namespace AgenToolsPlatform\Core\Security {
    use AgenToolsPlatform\Core\Common\SourceIdentity;
    use AgenToolsPlatform\Core\Common\TenantId;
    final readonly class HostIdentity { public function __construct(public TenantId $tenant, public string $policyRevision) {} }
    final readonly class ExecutionContext { public function __construct(public HostIdentity $identity) {} }
    final readonly class TrustedInput { public function __construct(public ExecutionContext $context, public SourceIdentity $source, public \AgenToolsPlatform\Core\Common\InputPayload $payload) {} }
}

namespace AgenToolsPlatform\Postgres\Runtime {
    final readonly class RepositoryContext {}
}

namespace AgenToolsPlatform\Postgres\Inbox {
    use AgenToolsPlatform\Core\Common\AcceptedTurn;
    use AgenToolsPlatform\Core\Common\CanonicalHasher;
    use AgenToolsPlatform\Core\Common\IntegrityConflict;
    use AgenToolsPlatform\Core\Common\TurnIdValue;
    use AgenToolsPlatform\Core\Context\ContextSnapshot;
    use AgenToolsPlatform\Core\Security\TrustedInput;
    final class IntakeRepository {
        public int $acceptCalls = 0;
        /** @var array<string, array{turnId: string, hash: string}> */
        public array $rows = [];
        public function __construct(private CanonicalHasher $hasher) {}
        public function accept(TrustedInput $input, ContextSnapshot $snapshot): AcceptedTurn {
            $this->acceptCalls++;
            $key = $input->source->key($this->hasher);
            $hash = $input->source->payloadHash($input->payload, $this->hasher);
            if (isset($this->rows[$key->value])) {
                if (! hash_equals($this->rows[$key->value]['hash'], $hash->value)) {
                    throw new IntegrityConflict('conflict');
                }
                return new AcceptedTurn($key, $hash, new TurnIdValue($this->rows[$key->value]['turnId']));
            }
            $turnId = 'pg-turn-'.(count($this->rows) + 1);
            $this->rows[$key->value] = ['turnId' => $turnId, 'hash' => $hash->value];
            return new AcceptedTurn($key, $hash, new TurnIdValue($turnId));
        }
    }
}

namespace {
    use AgenTools\Chatom\Bridge\AgentRouteGuard;
    use AgenTools\Chatom\Bridge\BridgeAccess;
    use AgenTools\Chatom\Bridge\BridgeFailure;
    use AgenTools\Chatom\Bridge\BridgeScope;
    use AgenTools\Chatom\Bridge\IncomingConsumer;
    use AgenTools\Chatom\Bridge\IncomingDelivery;
    use AgenTools\Chatom\Contracts\AssistantDirectory;
    use AgenTools\Chatom\Contracts\IncomingInbox;
    use AgenTools\Chatom\Contracts\OwnerVisibility;
    use AgenTools\Chatom\Data\InboxAcceptance;
    use AgenTools\Chatom\Data\IncomingInput;
    use AgenTools\Chatom\Lifecycle\SourceLifecycle;
    use AgenTools\Chatom\Platform\IntakeContext;
    use AgenTools\Chatom\Platform\PostgresInbox;
    use AgenTools\Chatom\SourceAccess;
    use AgenTools\Chatom\TranscriptServiceProvider;
    use AgenToolsPlatform\Core\Common\CanonicalHasher;
    use AgenToolsPlatform\Core\Common\InputPayload;
    use AgenToolsPlatform\Core\Common\InstanceId;
    use AgenToolsPlatform\Core\Common\PayloadHash;
    use AgenToolsPlatform\Core\Common\Ref;
    use AgenToolsPlatform\Core\Common\TenantId;
    use AgenToolsPlatform\Core\Context\ContextSnapshot;
    use AgenToolsPlatform\Core\Security\ExecutionContext;
    use AgenToolsPlatform\Core\Security\HostIdentity;
    use AgenToolsPlatform\Postgres\Inbox\IntakeRepository;
    use Chatom\Actors\Contracts\Actor;
    use Chatom\Actors\Contracts\ActorDirectory;
    use Chatom\Actors\Data\ActorRef;
    use Chatom\Actors\Enums\ActorKind;
    use Chatom\Authorization\Contracts\ChannelAccess;
    use Chatom\Authorization\Data\AccessDecision;
    use Chatom\Authorization\Data\AuthorizedChannel;
    use Chatom\Authorization\Data\LockedChannel;
    use Chatom\Authorization\Enums\ChannelAccessIntent;
    use Chatom\Channels\Contracts\GrantableAction;
    use Chatom\Channels\Data\ChannelId;
    use Chatom\Documents\Data\MessageDocument;
    use Chatom\Messages\Contracts\MessageSnapshotReader;
    use Chatom\Messages\Contracts\ViewerMessageReader;
    use Chatom\Messages\Data\MessageId;
    use Chatom\Messages\Data\MessageSnapshot;
    use Chatom\Messages\Data\MessageView;
    use Chatom\Messages\Data\ViewerMessageHistory;
    use Chatom\Messages\Enums\MessageReadVisibility;
    use Chatom\Messages\Enums\MessageStatus;
    use Chatom\Messages\Enums\MessageType;
    use Chatom\Operations\Pipeline\OperationContext;
    use Chatom\Outbox\Data\DeliveryId;
    use Chatom\Outbox\Data\DeliveryRecord;
    use Chatom\Outbox\Data\DeliverySource;
    use Chatom\Spaces\Contracts\SpaceDefinitions;
    use Chatom\Spaces\Contracts\SpaceTransactions;
    use Chatom\Spaces\Contracts\TenantContext;
    use Chatom\Spaces\Data\SpaceId;
    use Chatom\Spaces\Data\TenantKey;
    use Chatom\Spaces\Space;
    use Chatom\Support\Data\Page;
    use Illuminate\Database\Connection;
    use Illuminate\Database\Eloquent\Model;
    use Illuminate\Database\Schema\Builder;
    use Illuminate\Database\SQLiteConnection;
    use Illuminate\Foundation\Application;
    use Illuminate\Http\Request;

    $config = json_decode((string) stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    foreach ($config['autoloaders'] as $autoloader) {
        require_once $autoloader;
    }
    foreach (\Composer\Autoload\ClassLoader::getRegisteredLoaders() as $loader) {
        foreach ($config['psr4'] as $prefix => $paths) {
            if (! str_starts_with($prefix, 'AgenToolsPlatform\\')) {
                $loader->addPsr4($prefix, $paths);
            }
        }
        $loader->addPsr4('AgenTools\\Chatom\\', $config['root'].'/integrations/agentools-chatom/src/', prepend: true);
    }

    $botId = '00000000-0000-4000-8000-000000000010';
    $channelId = '00000000-0000-4000-8000-000000000020';
    $messageUuid = '00000000-0000-4000-8000-000000000030';
    $spaceId = SpaceId::from('default');
    $human = ActorRef::of(ActorRef::USER, '00000000-0000-4000-8000-000000000001');

    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE sp1_agentools_sources (source_key TEXT PRIMARY KEY, watermark INTEGER NOT NULL, admitted INTEGER NOT NULL, closed INTEGER NOT NULL, purged INTEGER NOT NULL)');
    $pdo->exec('CREATE TABLE sp1_messages (id TEXT PRIMARY KEY, extra_data TEXT NULL)');
    $connection = new SQLiteConnection($pdo, ':memory:', '', ['driver' => 'sqlite']);
    $space = new Space(id: 'default', idStrategy: 'uuid7', tablePrefix: 'sp1', connection: 'sqlite');

    $spaces = new class($space) implements SpaceDefinitions {
        public function __construct(private Space $s) {}
        public function get(SpaceId $id): Space { return $this->s; }
        public function all(): array { return [$this->s]; }
        public function has(SpaceId $id): bool { return $id->value === 'default'; }
        public function default(): Space { return $this->s; }
    };
    $transactions = new class($connection) implements SpaceTransactions {
        public function __construct(private Connection $c) {}
        public function run(SpaceId $s, Closure $w): mixed { return $this->c->transaction($w); }
        public function afterCommit(SpaceId $s, Closure $cb): void { $cb(); }
        public function connection(SpaceId $s): Connection { return $this->c; }
        public function schema(SpaceId $s): Builder { return $this->c->getSchemaBuilder(); }
        public function assertSame(SpaceId $s, Model $m): void {}
    };
    $tenantContext = new class implements TenantContext {
        public function current(): ?TenantKey { return TenantKey::from('tenant-a'); }
    };
    $scope = new BridgeScope($spaces, $tenantContext);
    $now = new DateTimeImmutable('2026-01-01T00:00:00Z');
    $snapshot = new MessageSnapshot(
        id: MessageId::from($messageUuid),
        channel: ChannelId::from($channelId),
        sender: $human,
        type: MessageType::Regular,
        status: MessageStatus::Sent,
        content: MessageDocument::fromPlainText('Hello PG'),
        body: 'Hello PG',
        silent: false,
        parent: null,
        threadRoot: null,
        replyTo: null,
        position: 1,
        revision: 1,
        createdAt: $now,
        updatedAt: $now,
        editedAt: null,
    );
    $lifecycle = (new ReflectionClass(SourceLifecycle::class))->newInstanceWithoutConstructor();
    $refTx = new ReflectionProperty(SourceLifecycle::class, 'transactions');
    $refTx->setValue($lifecycle, $transactions);
    $refSp = new ReflectionProperty(SourceLifecycle::class, 'spaces');
    $refSp->setValue($lifecycle, $spaces);
    $refSc = new ReflectionProperty(SourceLifecycle::class, 'scope');
    $refSc->setValue($lifecycle, $scope);

    $sourceRef = \AgenTools\Chatom\Data\SourceReference::fromArray(['owner' => 'chatom', 'id' => $messageUuid, 'channel_id' => $channelId]);
    $sourceKey = $lifecycle->sourceKey('tenant-a', $spaceId, $sourceRef);
    $pdo->prepare('INSERT INTO sp1_agentools_sources (source_key, watermark, admitted, closed, purged) VALUES (:k, 1, 1, 0, 0)')->execute([':k' => $sourceKey]);
    $pdo->prepare('INSERT INTO sp1_messages (id, extra_data) VALUES (:id, NULL)')->execute([':id' => $messageUuid]);

    $actors = new class implements ActorDirectory {
        public function resolve(ActorRef $ref): Actor { throw new RuntimeException('unused'); }
        public function resolveMany(array $refs): array { return []; }
        public function refOf(Actor $actor): ActorRef { throw new RuntimeException('unused'); }
        public function kindOf(ActorRef $ref): ActorKind { return $ref->type === ActorRef::USER ? ActorKind::Human : ActorKind::Agent; }
        public function authenticate(Request $request): ?ActorRef { return null; }
    };
    $reader = new class($snapshot) implements MessageSnapshotReader {
        public function __construct(private MessageSnapshot $s) {}
        public function find(SpaceId $space, MessageId $id): ?MessageSnapshot { return $id->value === $this->s->id->value ? $this->s : null; }
        public function findMany(SpaceId $space, array $ids): array { return [$this->s]; }
    };
    $channelAccess = new class implements ChannelAccess {
        public function view(SpaceId $space, ChannelId $channel, ActorRef $actor): bool { return true; }
        public function decide(SpaceId $space, ChannelId $channel, ActorRef $actor, GrantableAction $action): AccessDecision { throw new LogicException('unused'); }
        public function lock(OperationContext $context, ChannelId $channel): LockedChannel { throw new LogicException('unused'); }
        public function reauthorize(OperationContext $context, LockedChannel $channel, ?GrantableAction $action, ChannelAccessIntent $intent = ChannelAccessIntent::Read): AuthorizedChannel { throw new LogicException('unused'); }
    };
    $viewerReader = new class implements ViewerMessageReader {
        public function history(ViewerMessageHistory $query): Page { return new Page([], null); }
        public function visibilityOf(SpaceId $space, ActorRef $viewer, array $references): array {
            $result = [];
            foreach ($references as $ref) {
                $result[$ref->message->value] = MessageReadVisibility::Visible;
            }
            return $result;
        }
    };
    $ownerVisibility = new class implements OwnerVisibility {
        public function visible(SpaceId $space, ActorRef $viewer, array $sources): array {
            $result = [];
            foreach ($sources as $source) {
                $result[$source->key()] = true;
            }
            return $result;
        }
    };
    $assistants = new class implements AssistantDirectory {
        public function resolveMany(array $ids): array {
            $out = [];
            foreach ($ids as $id) {
                $out[$id] = new \AgenTools\Chatom\Data\AssistantActor($id, 'Assistant');
            }
            return $out;
        }
    };

    $sourceAccess = new SourceAccess($channelAccess, $viewerReader, $ownerVisibility);
    $bridgeAccess = new BridgeAccess($sourceAccess, $reader, $assistants, $scope, $lifecycle);
    $guard = new AgentRouteGuard(transactions: $transactions, spaces: $spaces, actors: $actors);

    $legacyEventId = 'evt-pg-m2-001';
    $legacyPayload = [
        'version' => 1,
        'tenant' => 'tenant-a',
        'origin' => 'default',
        'space' => 'default',
        'event_id' => $legacyEventId,
        'family' => 'message.created',
        'source' => ['owner' => 'chatom', 'id' => $messageUuid, 'channel_id' => $channelId],
        'revision' => 1,
        'assistant' => $botId,
        'destination_revision' => 'policy-v1',
        'audience_policy' => 'agentools.initial-text.v1',
    ];
    $decoded = IncomingInput::fromArray($legacyPayload);
    $record = new DeliveryRecord(
        deliveryId: DeliveryId::from('01945c00-0000-7000-8000-000000002401'),
        source: DeliverySource::event($legacyEventId),
        sourceEventId: $legacyEventId,
        space: $spaceId,
        key: IncomingConsumer::KEY,
        destinationKey: $decoded->legacyKey(),
        version: 1,
        attempt: 1,
        payload: $legacyPayload,
        scope: [],
    );

    $hasher = new CanonicalHasher;
    $intake = new IntakeRepository($hasher);
    $prepareCalls = 0;
    $prepare = static function (IncomingInput $input) use ($botId, &$prepareCalls): IntakeContext {
        $prepareCalls++;
        $tenant = new TenantId('tenant-a');
        return new IntakeContext(
            new ExecutionContext(new HostIdentity($tenant, 'policy-v1')),
            new ContextSnapshot,
            new InstanceId($tenant, $botId),
            new InputPayload(new Ref($tenant, 'input:'.$input->key()), new PayloadHash('sha-256:'.$input->hash())),
        );
    };

    // Existing 3-argument PostgresInbox construction (no $environment, no $legacyLookup).
    $pgInbox = new PostgresInbox($intake, $hasher, $prepare);

    $buildHandler = static function (?Closure $lookup, ?bool $fenced) use ($pgInbox, $bridgeAccess, $reader, $actors, $guard): IncomingDelivery {
        $app = new Application;
        (new TranscriptServiceProvider($app))->register();
        $app->instance(IncomingInbox::class, $pgInbox);
        $app->instance(BridgeAccess::class, $bridgeAccess);
        $app->instance(MessageSnapshotReader::class, $reader);
        $app->instance(ActorDirectory::class, $actors);
        $app->instance(AgentRouteGuard::class, $guard);
        if ($lookup !== null) {
            $app->instance(IncomingDelivery::LEGACY_RECONCILER_BINDING, $lookup);
        }
        if ($fenced !== null) {
            $app->instance(IncomingDelivery::LEGACY_WRITERS_FENCED_BINDING, $fenced);
        }
        /** @var IncomingDelivery $handler */
        $handler = $app->make(IncomingDelivery::class);
        return $handler;
    };

    $out = [];

    // 1) No provider lookup bound on 3-arg PostgresInbox -> fails closed with LEGACY_RECEIPT_RECONCILIATION_UNAVAILABLE.
    try {
        $buildHandler(null, null)->deliver($record);
        $out['no_lookup'] = 'unexpected_success';
    } catch (BridgeFailure $f) {
        $out['no_lookup'] = $f->reason;
    }

    // 2) Provider lookup returning authoritative null WITHOUT fencing -> defers with LEGACY_WRITERS_NOT_FENCED (1 lookup, 0 intake).
    $missCallsUnfenced = 0;
    $prepareCalls = 0;
    try {
        $buildHandler(static function (IncomingInput $i) use (&$missCallsUnfenced): ?InboxAcceptance {
            $missCallsUnfenced++;
            return null;
        }, null)->deliver($record);
        $out['unfenced_miss'] = 'unexpected_success';
    } catch (BridgeFailure $f) {
        $out['unfenced_miss'] = $f->reason;
    }
    $out['unfenced_miss_lookup_calls'] = $missCallsUnfenced;
    $out['unfenced_miss_prepare_calls'] = $prepareCalls;
    $out['unfenced_miss_intake_calls'] = $intake->acceptCalls;

    // 3) Provider lookup returning authoritative null WITH fencing -> succeeds with canonical admission (1 lookup, 1 prepare, 1 intake)!
    $missCallsFenced = 0;
    $prepareCalls = 0;
    $fencedHandler = $buildHandler(static function (IncomingInput $i) use (&$missCallsFenced): ?InboxAcceptance {
        $missCallsFenced++;
        return null;
    }, true);
    $firstResult = $fencedHandler->deliver($record);
    $out['fenced_miss_outcome'] = $firstResult->outcome->value;
    $out['fenced_miss_lookup_calls'] = $missCallsFenced;
    $out['fenced_miss_prepare_calls'] = $prepareCalls;
    $out['fenced_miss_intake_calls'] = $intake->acceptCalls;
    $out['fenced_miss_turns'] = count($intake->rows);

    // 4) Idempotent retry of the same v1 delivery -> replays canonical Turn, still 1 total Turn!
    $retryResult = $fencedHandler->deliver($record);
    $out['retry_outcome'] = $retryResult->outcome->value;
    $out['retry_turns'] = count($intake->rows);
    $out['retry_lookup_calls'] = $missCallsFenced;

    // 5) Provider lookup returning existing legacy InboxAcceptance hit (even unfenced!) -> succeeds without calling intake!
    $hitLookupCalls = 0;
    $intakeBeforeHit = $intake->acceptCalls;
    $hitResult = $buildHandler(static function (IncomingInput $i) use (&$hitLookupCalls): ?InboxAcceptance {
        $hitLookupCalls++;
        return new InboxAcceptance($i->legacyKey(), $i->legacyHash(), $i->legacyKey(), 'legacy-pg-turn-9');
    }, false)->deliver($record);
    $out['hit_outcome'] = $hitResult->outcome->value;
    $out['hit_lookup_calls'] = $hitLookupCalls;
    $out['hit_intake_delta'] = $intake->acceptCalls - $intakeBeforeHit;

    // 6) Unexpected non-null/non-InboxAcceptance return value (false) fails retryably with LEGACY_RECEIPT_LOOKUP_UNAVAILABLE!
    $intakeBeforeBad = $intake->acceptCalls;
    try {
        $buildHandler(static fn (IncomingInput $i): mixed => false, true)->deliver($record);
        $out['bad_return'] = 'unexpected_success';
    } catch (BridgeFailure $f) {
        $out['bad_return'] = $f->reason;
    }
    $out['bad_return_intake_delta'] = $intake->acceptCalls - $intakeBeforeBad;

    echo json_encode($out, JSON_THROW_ON_ERROR);
}
PHP;

        $scriptFile = tempnam(sys_get_temp_dir(), 'chatom-p03-r6-pg-');
        self::assertIsString($scriptFile);
        file_put_contents($scriptFile, $probeScript);
        try {
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];
            $process = proc_open([PHP_BINARY, $scriptFile], $descriptors, $io);
            self::assertIsResource($process);
            fwrite($io[0], json_encode(['root' => $root, 'autoloaders' => $autoloaders, 'psr4' => $psr4Map], JSON_THROW_ON_ERROR));
            fclose($io[0]);
            $stdout = stream_get_contents($io[1]);
            $stderr = stream_get_contents($io[2]);
            fclose($io[1]);
            fclose($io[2]);
            $exitCode = proc_close($process);
            self::assertSame(0, $exitCode, 'PostgresInbox probe failed: '.(string) $stderr."\nSTDOUT: ".(string) $stdout);

            /** @var array<string, mixed> $observed */
            $observed = json_decode((string) $stdout, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('LEGACY_RECEIPT_RECONCILIATION_UNAVAILABLE', $observed['no_lookup']);
            self::assertSame('LEGACY_WRITERS_NOT_FENCED', $observed['unfenced_miss']);
            self::assertSame(1, $observed['unfenced_miss_lookup_calls']);
            self::assertSame(1, $observed['unfenced_miss_prepare_calls']);
            self::assertSame(0, $observed['unfenced_miss_intake_calls']);
            self::assertSame('succeeded', $observed['fenced_miss_outcome']);
            self::assertSame(1, $observed['fenced_miss_lookup_calls']);
            self::assertSame(1, $observed['fenced_miss_prepare_calls']);
            self::assertSame(1, $observed['fenced_miss_intake_calls']);
            self::assertSame(1, $observed['fenced_miss_turns']);
            self::assertSame('succeeded', $observed['retry_outcome']);
            self::assertSame(1, $observed['retry_turns']);
            self::assertSame(2, $observed['retry_lookup_calls']);
            self::assertSame('succeeded', $observed['hit_outcome']);
            self::assertSame(1, $observed['hit_lookup_calls']);
            self::assertSame(0, $observed['hit_intake_delta']);
            self::assertSame('LEGACY_RECEIPT_LOOKUP_UNAVAILABLE', $observed['bad_return']);
            self::assertSame(0, $observed['bad_return_intake_delta']);
        } finally {
            @unlink($scriptFile);
        }
    }

    public function testProviderExplicitNegativeFencingOverridesPreconfiguredFencedPostgresInbox(): void
    {
        $root = dirname(__DIR__, 4);
        $autoloaders = [];
        $psr4Map = [];
        foreach (ClassLoader::getRegisteredLoaders() as $dir => $loader) {
            $autoloadPath = $dir.'/autoload.php';
            if (is_file($autoloadPath)) {
                $autoloaders[] = $autoloadPath;
            }
            foreach ($loader->getPrefixesPsr4() as $prefix => $paths) {
                $psr4Map[$prefix] = array_values(array_unique([...($psr4Map[$prefix] ?? []), ...$paths]));
            }
        }

        // Executes real TranscriptServiceProvider + preconfigured fenced PostgresInbox (legacyWritersFenced: true)
        // + IncomingDelivery against a shared source-key-unique owner store and an active legacy base worker.
        // Verifies explicit negative fencing (literal false, closure returning false, container bind returning false,
        // and direct IncomingDelivery(..., legacyWritersFenced: false)) overrides constructor fencing and prevents
        // duplicate Turns, while absent (null) binding preserves the preconfigured fenced adapter.
        $probeScript = <<<'PHP'
<?php
declare(strict_types=1);

namespace AgenToolsPlatform\Core\Common {
    final readonly class TenantId { public function __construct(public string $value) {} }
    final readonly class InstanceId { public function __construct(public TenantId $tenant, public string $value) {} }
    final readonly class Ref { public function __construct(public TenantId $tenant, public string $value) {} }
    final readonly class PayloadHash { public function __construct(public string $value) {} }
    final readonly class InputPayload { public function __construct(public Ref $inputRef, public PayloadHash $contentHash) {} }
    final readonly class CanonicalHasher {}
    enum ErrorCode: string { case Cancelled = 'cancelled'; case AccessDenied = 'access_denied'; }
    final class ContractViolation extends \RuntimeException { public function __construct(public readonly ErrorCode $errorCode) { parent::__construct($errorCode->value); } }
    final class IntegrityConflict extends \RuntimeException {}
    final readonly class SourceKeyValue { public function __construct(public string $value) {} }
    final readonly class TurnIdValue { public function __construct(public string $value) {} }
    final readonly class SourceIdentity {
        public function __construct(public InstanceId $instance, public string $kind, public string $eventId) {}
        public function key(CanonicalHasher $h): SourceKeyValue { return new SourceKeyValue(hash('sha256', $this->instance->value.'|'.$this->kind.'|'.$this->eventId)); }
        public function payloadHash(InputPayload $payload, CanonicalHasher $h): PayloadHash { return $payload->contentHash; }
    }
    final readonly class AcceptedTurn {
        public function __construct(public SourceKeyValue $sourceKey, public PayloadHash $payloadHash, public TurnIdValue $turnId) {}
        public function replay(SourceIdentity $source, PayloadHash $hash, CanonicalHasher $h): void {
            if ($source->key($h)->value !== $this->sourceKey->value || ! hash_equals($this->payloadHash->value, $hash->value)) {
                throw new IntegrityConflict('mismatch');
            }
        }
    }
}

namespace AgenToolsPlatform\Core\Context {
    final readonly class ContextSnapshot {}
}

namespace AgenToolsPlatform\Core\Security {
    use AgenToolsPlatform\Core\Common\SourceIdentity;
    use AgenToolsPlatform\Core\Common\TenantId;
    final readonly class HostIdentity { public function __construct(public TenantId $tenant, public string $policyRevision) {} }
    final readonly class ExecutionContext { public function __construct(public HostIdentity $identity) {} }
    final readonly class TrustedInput { public function __construct(public ExecutionContext $context, public SourceIdentity $source, public \AgenToolsPlatform\Core\Common\InputPayload $payload) {} }
}

namespace AgenToolsPlatform\Postgres\Runtime {
    final readonly class RepositoryContext {}
}

namespace AgenToolsPlatform\Postgres\Inbox {
    use AgenToolsPlatform\Core\Common\AcceptedTurn;
    use AgenToolsPlatform\Core\Common\CanonicalHasher;
    use AgenToolsPlatform\Core\Common\IntegrityConflict;
    use AgenToolsPlatform\Core\Common\TurnIdValue;
    use AgenToolsPlatform\Core\Context\ContextSnapshot;
    use AgenToolsPlatform\Core\Security\TrustedInput;
    final class IntakeRepository {
        public int $acceptCalls = 0;
        /** @var array<string, array{turnId: string, hash: string, eventId: string}> */
        public array $rows = [];
        public function __construct(private CanonicalHasher $hasher) {}
        public function accept(TrustedInput $input, ContextSnapshot $snapshot): AcceptedTurn {
            $this->acceptCalls++;
            $key = $input->source->key($this->hasher);
            $hash = $input->source->payloadHash($input->payload, $this->hasher);
            if (isset($this->rows[$key->value])) {
                if (! hash_equals($this->rows[$key->value]['hash'], $hash->value)) {
                    throw new IntegrityConflict('conflict');
                }
                return new AcceptedTurn($key, $hash, new TurnIdValue($this->rows[$key->value]['turnId']));
            }
            $turnId = 'pg-turn-'.(count($this->rows) + 1);
            $this->rows[$key->value] = ['turnId' => $turnId, 'hash' => $hash->value, 'eventId' => $input->source->eventId];
            return new AcceptedTurn($key, $hash, new TurnIdValue($turnId));
        }
    }
}

namespace {
    use AgenTools\Chatom\Bridge\AgentRouteGuard;
    use AgenTools\Chatom\Bridge\BridgeAccess;
    use AgenTools\Chatom\Bridge\BridgeFailure;
    use AgenTools\Chatom\Bridge\BridgeScope;
    use AgenTools\Chatom\Bridge\IncomingConsumer;
    use AgenTools\Chatom\Bridge\IncomingDelivery;
    use AgenTools\Chatom\Contracts\AssistantDirectory;
    use AgenTools\Chatom\Contracts\IncomingInbox;
    use AgenTools\Chatom\Contracts\OwnerVisibility;
    use AgenTools\Chatom\Data\InboxAcceptance;
    use AgenTools\Chatom\Data\IncomingInput;
    use AgenTools\Chatom\Lifecycle\SourceLifecycle;
    use AgenTools\Chatom\Platform\IntakeContext;
    use AgenTools\Chatom\Platform\PostgresInbox;
    use AgenTools\Chatom\SourceAccess;
    use AgenTools\Chatom\TranscriptServiceProvider;
    use AgenToolsPlatform\Core\Common\CanonicalHasher;
    use AgenToolsPlatform\Core\Common\InputPayload;
    use AgenToolsPlatform\Core\Common\InstanceId;
    use AgenToolsPlatform\Core\Common\PayloadHash;
    use AgenToolsPlatform\Core\Common\Ref;
    use AgenToolsPlatform\Core\Common\SourceIdentity;
    use AgenToolsPlatform\Core\Common\TenantId;
    use AgenToolsPlatform\Core\Context\ContextSnapshot;
    use AgenToolsPlatform\Core\Security\ExecutionContext;
    use AgenToolsPlatform\Core\Security\HostIdentity;
    use AgenToolsPlatform\Core\Security\TrustedInput;
    use AgenToolsPlatform\Postgres\Inbox\IntakeRepository;
    use Chatom\Actors\Contracts\Actor;
    use Chatom\Actors\Contracts\ActorDirectory;
    use Chatom\Actors\Data\ActorRef;
    use Chatom\Actors\Enums\ActorKind;
    use Chatom\Authorization\Contracts\ChannelAccess;
    use Chatom\Authorization\Data\AccessDecision;
    use Chatom\Authorization\Data\AuthorizedChannel;
    use Chatom\Authorization\Data\LockedChannel;
    use Chatom\Authorization\Enums\ChannelAccessIntent;
    use Chatom\Channels\Contracts\GrantableAction;
    use Chatom\Channels\Data\ChannelId;
    use Chatom\Documents\Data\MessageDocument;
    use Chatom\Messages\Contracts\MessageSnapshotReader;
    use Chatom\Messages\Contracts\ViewerMessageReader;
    use Chatom\Messages\Data\MessageId;
    use Chatom\Messages\Data\MessageSnapshot;
    use Chatom\Messages\Data\ViewerMessageHistory;
    use Chatom\Messages\Enums\MessageReadVisibility;
    use Chatom\Messages\Enums\MessageStatus;
    use Chatom\Messages\Enums\MessageType;
    use Chatom\Operations\Pipeline\OperationContext;
    use Chatom\Outbox\Data\DeliveryId;
    use Chatom\Outbox\Data\DeliveryRecord;
    use Chatom\Outbox\Data\DeliverySource;
    use Chatom\Spaces\Contracts\SpaceDefinitions;
    use Chatom\Spaces\Contracts\SpaceTransactions;
    use Chatom\Spaces\Contracts\TenantContext;
    use Chatom\Spaces\Data\SpaceId;
    use Chatom\Spaces\Data\TenantKey;
    use Chatom\Spaces\Space;
    use Chatom\Support\Data\Page;
    use Illuminate\Database\Connection;
    use Illuminate\Database\Eloquent\Model;
    use Illuminate\Database\Schema\Builder;
    use Illuminate\Database\SQLiteConnection;
    use Illuminate\Foundation\Application;
    use Illuminate\Http\Request;

    $config = json_decode((string) stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    foreach ($config['autoloaders'] as $autoloader) {
        require_once $autoloader;
    }
    foreach (\Composer\Autoload\ClassLoader::getRegisteredLoaders() as $loader) {
        foreach ($config['psr4'] as $prefix => $paths) {
            if (! str_starts_with($prefix, 'AgenToolsPlatform\\')) {
                $loader->addPsr4($prefix, $paths);
            }
        }
        $loader->addPsr4('AgenTools\\Chatom\\', $config['root'].'/integrations/agentools-chatom/src/', prepend: true);
    }

    $botId = '00000000-0000-4000-8000-000000000010';
    $channelId = '00000000-0000-4000-8000-000000000020';
    $messageUuid = '00000000-0000-4000-8000-000000000030';
    $spaceId = SpaceId::from('default');
    $human = ActorRef::of(ActorRef::USER, '00000000-0000-4000-8000-000000000001');

    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE sp1_agentools_sources (source_key TEXT PRIMARY KEY, watermark INTEGER NOT NULL, admitted INTEGER NOT NULL, closed INTEGER NOT NULL, purged INTEGER NOT NULL)');
    $pdo->exec('CREATE TABLE sp1_messages (id TEXT PRIMARY KEY, extra_data TEXT NULL)');
    $connection = new SQLiteConnection($pdo, ':memory:', '', ['driver' => 'sqlite']);
    $space = new Space(id: 'default', idStrategy: 'uuid7', tablePrefix: 'sp1', connection: 'sqlite');

    $spaces = new class($space) implements SpaceDefinitions {
        public function __construct(private Space $s) {}
        public function get(SpaceId $id): Space { return $this->s; }
        public function all(): array { return [$this->s]; }
        public function has(SpaceId $id): bool { return $id->value === 'default'; }
        public function default(): Space { return $this->s; }
    };
    $transactions = new class($connection) implements SpaceTransactions {
        public function __construct(private Connection $c) {}
        public function run(SpaceId $s, Closure $w): mixed { return $this->c->transaction($w); }
        public function afterCommit(SpaceId $s, Closure $cb): void { $cb(); }
        public function connection(SpaceId $s): Connection { return $this->c; }
        public function schema(SpaceId $s): Builder { return $this->c->getSchemaBuilder(); }
        public function assertSame(SpaceId $s, Model $m): void {}
    };
    $tenantContext = new class implements TenantContext {
        public function current(): ?TenantKey { return TenantKey::from('tenant-a'); }
    };
    $scope = new BridgeScope($spaces, $tenantContext);
    $now = new DateTimeImmutable('2026-01-01T00:00:00Z');
    $snapshot = new MessageSnapshot(
        id: MessageId::from($messageUuid),
        channel: ChannelId::from($channelId),
        sender: $human,
        type: MessageType::Regular,
        status: MessageStatus::Sent,
        content: MessageDocument::fromPlainText('Hello M1'),
        body: 'Hello M1',
        silent: false,
        parent: null,
        threadRoot: null,
        replyTo: null,
        position: 1,
        revision: 1,
        createdAt: $now,
        updatedAt: $now,
        editedAt: null,
    );
    $lifecycle = (new ReflectionClass(SourceLifecycle::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty(SourceLifecycle::class, 'transactions'))->setValue($lifecycle, $transactions);
    (new ReflectionProperty(SourceLifecycle::class, 'spaces'))->setValue($lifecycle, $spaces);
    (new ReflectionProperty(SourceLifecycle::class, 'scope'))->setValue($lifecycle, $scope);

    $sourceRef = \AgenTools\Chatom\Data\SourceReference::fromArray(['owner' => 'chatom', 'id' => $messageUuid, 'channel_id' => $channelId]);
    $sourceKey = $lifecycle->sourceKey('tenant-a', $spaceId, $sourceRef);
    $pdo->prepare('INSERT INTO sp1_agentools_sources (source_key, watermark, admitted, closed, purged) VALUES (:k, 1, 1, 0, 0)')->execute([':k' => $sourceKey]);
    $pdo->prepare('INSERT INTO sp1_messages (id, extra_data) VALUES (:id, NULL)')->execute([':id' => $messageUuid]);

    $actors = new class implements ActorDirectory {
        public function resolve(ActorRef $ref): Actor { throw new RuntimeException('unused'); }
        public function resolveMany(array $refs): array { return []; }
        public function refOf(Actor $actor): ActorRef { throw new RuntimeException('unused'); }
        public function kindOf(ActorRef $ref): ActorKind { return $ref->type === ActorRef::USER ? ActorKind::Human : ActorKind::Agent; }
        public function authenticate(Request $request): ?ActorRef { return null; }
    };
    $reader = new class($snapshot) implements MessageSnapshotReader {
        public function __construct(private MessageSnapshot $s) {}
        public function find(SpaceId $space, MessageId $id): ?MessageSnapshot { return $id->value === $this->s->id->value ? $this->s : null; }
        public function findMany(SpaceId $space, array $ids): array { return [$this->s]; }
    };
    $channelAccess = new class implements ChannelAccess {
        public function view(SpaceId $space, ChannelId $channel, ActorRef $actor): bool { return true; }
        public function decide(SpaceId $space, ChannelId $channel, ActorRef $actor, GrantableAction $action): AccessDecision { throw new LogicException('unused'); }
        public function lock(OperationContext $context, ChannelId $channel): LockedChannel { throw new LogicException('unused'); }
        public function reauthorize(OperationContext $context, LockedChannel $channel, ?GrantableAction $action, ChannelAccessIntent $intent = ChannelAccessIntent::Read): AuthorizedChannel { throw new LogicException('unused'); }
    };
    $viewerReader = new class implements ViewerMessageReader {
        public function history(ViewerMessageHistory $query): Page { return new Page([], null); }
        public function visibilityOf(SpaceId $space, ActorRef $viewer, array $references): array {
            $result = [];
            foreach ($references as $ref) {
                $result[$ref->message->value] = MessageReadVisibility::Visible;
            }
            return $result;
        }
    };
    $ownerVisibility = new class implements OwnerVisibility {
        public function visible(SpaceId $space, ActorRef $viewer, array $sources): array {
            $result = [];
            foreach ($sources as $source) {
                $result[$source->key()] = true;
            }
            return $result;
        }
    };
    $assistants = new class implements AssistantDirectory {
        public function resolveMany(array $ids): array {
            $out = [];
            foreach ($ids as $id) {
                $out[$id] = new \AgenTools\Chatom\Data\AssistantActor($id, 'Assistant');
            }
            return $out;
        }
    };

    $sourceAccess = new SourceAccess($channelAccess, $viewerReader, $ownerVisibility);
    $bridgeAccess = new BridgeAccess($sourceAccess, $reader, $assistants, $scope, $lifecycle);
    $guard = new AgentRouteGuard(transactions: $transactions, spaces: $spaces, actors: $actors);

    $legacyEventId = 'evt-pg-m1-fencing-001';
    $legacyPayload = [
        'version' => 1,
        'tenant' => 'tenant-a',
        'origin' => 'default',
        'space' => 'default',
        'event_id' => $legacyEventId,
        'family' => 'message.created',
        'source' => ['owner' => 'chatom', 'id' => $messageUuid, 'channel_id' => $channelId],
        'revision' => 1,
        'assistant' => $botId,
        'destination_revision' => 'policy-v1',
        'audience_policy' => 'agentools.initial-text.v1',
    ];
    $decoded = IncomingInput::fromArray($legacyPayload);
    $record = new DeliveryRecord(
        deliveryId: DeliveryId::from('01945c00-0000-7000-8000-000000002501'),
        source: DeliverySource::event($legacyEventId),
        sourceEventId: $legacyEventId,
        space: $spaceId,
        key: IncomingConsumer::KEY,
        destinationKey: $decoded->legacyKey(),
        version: 1,
        attempt: 1,
        payload: $legacyPayload,
        scope: [],
    );

    $hasher = new CanonicalHasher;
    $prepare = static function (IncomingInput $input) use ($botId): IntakeContext {
        $tenant = new TenantId('tenant-a');
        return new IntakeContext(
            new ExecutionContext(new HostIdentity($tenant, 'policy-v1')),
            new ContextSnapshot,
            new InstanceId($tenant, $botId),
            new InputPayload(new Ref($tenant, 'input:'.$input->key()), new PayloadHash('sha-256:'.$input->hash())),
        );
    };

    $makeLookup = static function (IntakeRepository $intake) use ($hasher, $botId): Closure {
        return static function (IncomingInput $input) use ($intake, $hasher, $botId): ?InboxAcceptance {
            $tenant = new TenantId('tenant-a');
            $legacySource = new SourceIdentity(new InstanceId($tenant, $botId), 'chatom.initial.v1', $input->legacyKey());
            $legacySourceKey = $legacySource->key($hasher)->value;
            if (! isset($intake->rows[$legacySourceKey])) {
                return null;
            }
            return new InboxAcceptance($input->legacyKey(), $input->legacyHash(), $legacySourceKey, $intake->rows[$legacySourceKey]['turnId']);
        };
    };

    $commitBaseLegacyWorker = static function (IntakeRepository $intake, IncomingInput $input) use ($botId): void {
        $tenant = new TenantId('tenant-a');
        $source = new SourceIdentity(new InstanceId($tenant, $botId), 'chatom.initial.v1', $input->legacyKey());
        $payload = new InputPayload(new Ref($tenant, 'input:'.$input->legacyKey()), new PayloadHash('sha-256:'.$input->legacyHash()));
        $intake->accept(new TrustedInput(new ExecutionContext(new HostIdentity($tenant, 'policy-v1')), $source, $payload), new ContextSnapshot);
    };

    $buildProviderHandler = static function (PostgresInbox $pgInbox, ?Closure $configureFencing) use ($bridgeAccess, $reader, $actors, $guard): IncomingDelivery {
        $app = new Application;
        (new TranscriptServiceProvider($app))->register();
        $app->instance(IncomingInbox::class, $pgInbox);
        $app->instance(BridgeAccess::class, $bridgeAccess);
        $app->instance(MessageSnapshotReader::class, $reader);
        $app->instance(ActorDirectory::class, $actors);
        $app->instance(AgentRouteGuard::class, $guard);
        if ($configureFencing !== null) {
            $configureFencing($app);
        }
        /** @var IncomingDelivery $handler */
        $handler = $app->make(IncomingDelivery::class);
        return $handler;
    };

    $out = [];

    // 1) Preconfigured fenced PostgresInbox + explicit provider literal `false` -> defers retryably (0 turns),
    //    active base worker commits legacy key (1 turn), candidate retry reconciles legacy receipt (still 1 turn!).
    $intake1 = new IntakeRepository($hasher);
    $fencedPg1 = new PostgresInbox($intake1, $hasher, $prepare, legacyLookup: $makeLookup($intake1), legacyWritersFenced: true);
    $handlerLiteralFalse = $buildProviderHandler($fencedPg1, static function (Application $app): void {
        $app->instance(IncomingDelivery::LEGACY_WRITERS_FENCED_BINDING, false);
    });
    try {
        $handlerLiteralFalse->deliver($record);
        $out['literal_false_before_base'] = 'unexpected_success';
    } catch (BridgeFailure $f) {
        $out['literal_false_before_base'] = $f->reason;
    }
    $out['literal_false_turns_before_base'] = count($intake1->rows);
    $out['literal_false_intake_before_base'] = $intake1->acceptCalls;
    // Active old worker now processes the same queued v1 delivery and commits legacyKey.
    $commitBaseLegacyWorker($intake1, $decoded);
    $intakeAfterBase = $intake1->acceptCalls;
    // Candidate retries the same v1 delivery and reconciles the base worker's Turn (0 new intake calls, 1 total Turn).
    $out['literal_false_after_base'] = $handlerLiteralFalse->deliver($record)->outcome->value;
    $out['literal_false_turns_after_base'] = count($intake1->rows);
    $out['literal_false_candidate_intake_after_base'] = $intake1->acceptCalls - $intakeAfterBase;

    // 2) Preconfigured fenced PostgresInbox + provider instance closure returning `false` -> defers (0 turns).
    $intake2 = new IntakeRepository($hasher);
    $fencedPg2 = new PostgresInbox($intake2, $hasher, $prepare, legacyLookup: $makeLookup($intake2), legacyWritersFenced: true);
    $handlerClosureFalse = $buildProviderHandler($fencedPg2, static function (Application $app): void {
        $app->instance(IncomingDelivery::LEGACY_WRITERS_FENCED_BINDING, static fn (): bool => false);
    });
    try {
        $handlerClosureFalse->deliver($record);
        $out['closure_false'] = 'unexpected_success';
    } catch (BridgeFailure $f) {
        $out['closure_false'] = $f->reason;
    }
    $out['closure_false_turns'] = count($intake2->rows);

    // 3) Preconfigured fenced PostgresInbox + container `bind()` factory returning `false` -> defers (0 turns).
    $intake3 = new IntakeRepository($hasher);
    $fencedPg3 = new PostgresInbox($intake3, $hasher, $prepare, legacyLookup: $makeLookup($intake3), legacyWritersFenced: true);
    $handlerBindFalse = $buildProviderHandler($fencedPg3, static function (Application $app): void {
        $app->bind(IncomingDelivery::LEGACY_WRITERS_FENCED_BINDING, static fn (): bool => false);
    });
    try {
        $handlerBindFalse->deliver($record);
        $out['bind_false'] = 'unexpected_success';
    } catch (BridgeFailure $f) {
        $out['bind_false'] = $f->reason;
    }
    $out['bind_false_turns'] = count($intake3->rows);

    // 4) Preconfigured fenced PostgresInbox + direct IncomingDelivery(..., legacyWritersFenced: false) -> defers (0 turns).
    $intake4 = new IntakeRepository($hasher);
    $fencedPg4 = new PostgresInbox($intake4, $hasher, $prepare, legacyLookup: $makeLookup($intake4), legacyWritersFenced: true);
    $directFalse = new IncomingDelivery($fencedPg4, $bridgeAccess, $reader, $actors, $guard, legacyWritersFenced: false);
    try {
        $directFalse->deliver($record);
        $out['direct_false'] = 'unexpected_success';
    } catch (BridgeFailure $f) {
        $out['direct_false'] = $f->reason;
    }
    $out['direct_false_turns'] = count($intake4->rows);

    // 5) Preconfigured fenced PostgresInbox + absent provider binding (null) -> preserves constructor fencing -> succeeds (1 turn).
    $intake5 = new IntakeRepository($hasher);
    $fencedPg5 = new PostgresInbox($intake5, $hasher, $prepare, legacyLookup: $makeLookup($intake5), legacyWritersFenced: true);
    $handlerAbsent = $buildProviderHandler($fencedPg5, null);
    $out['absent_binding_outcome'] = $handlerAbsent->deliver($record)->outcome->value;
    $out['absent_binding_retry_outcome'] = $handlerAbsent->deliver($record)->outcome->value;
    $out['absent_binding_turns'] = count($intake5->rows);

    // 6) Preconfigured fenced PostgresInbox + direct IncomingDelivery(...) omitting override (null) -> preserves constructor fencing (1 turn).
    $intake6 = new IntakeRepository($hasher);
    $fencedPg6 = new PostgresInbox($intake6, $hasher, $prepare, legacyLookup: $makeLookup($intake6), legacyWritersFenced: true);
    $directOmitted = new IncomingDelivery($fencedPg6, $bridgeAccess, $reader, $actors, $guard);
    $out['direct_omitted_outcome'] = $directOmitted->deliver($record)->outcome->value;
    $out['direct_omitted_turns'] = count($intake6->rows);

    echo json_encode($out, JSON_THROW_ON_ERROR);
}
PHP;

        $scriptFile = tempnam(sys_get_temp_dir(), 'chatom-p03-r7-m1-');
        self::assertIsString($scriptFile);
        file_put_contents($scriptFile, $probeScript);
        try {
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];
            $process = proc_open([PHP_BINARY, $scriptFile], $descriptors, $io);
            self::assertIsResource($process);
            fwrite($io[0], json_encode(['root' => $root, 'autoloaders' => $autoloaders, 'psr4' => $psr4Map], JSON_THROW_ON_ERROR));
            fclose($io[0]);
            $stdout = stream_get_contents($io[1]);
            $stderr = stream_get_contents($io[2]);
            fclose($io[1]);
            fclose($io[2]);
            $exitCode = proc_close($process);
            self::assertSame(0, $exitCode, 'PostgresInbox M1 negative fencing probe failed: '.(string) $stderr."\nSTDOUT: ".(string) $stdout);

            /** @var array<string, mixed> $observed */
            $observed = json_decode((string) $stdout, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('LEGACY_WRITERS_NOT_FENCED', $observed['literal_false_before_base']);
            self::assertSame(0, $observed['literal_false_turns_before_base']);
            self::assertSame(0, $observed['literal_false_intake_before_base']);
            self::assertSame('succeeded', $observed['literal_false_after_base']);
            self::assertSame(1, $observed['literal_false_turns_after_base']);
            self::assertSame(0, $observed['literal_false_candidate_intake_after_base']);
            self::assertSame('LEGACY_WRITERS_NOT_FENCED', $observed['closure_false']);
            self::assertSame(0, $observed['closure_false_turns']);
            self::assertSame('LEGACY_WRITERS_NOT_FENCED', $observed['bind_false']);
            self::assertSame(0, $observed['bind_false_turns']);
            self::assertSame('LEGACY_WRITERS_NOT_FENCED', $observed['direct_false']);
            self::assertSame(0, $observed['direct_false_turns']);
            self::assertSame('succeeded', $observed['absent_binding_outcome']);
            self::assertSame('succeeded', $observed['absent_binding_retry_outcome']);
            self::assertSame(1, $observed['absent_binding_turns']);
            self::assertSame('succeeded', $observed['direct_omitted_outcome']);
            self::assertSame(1, $observed['direct_omitted_turns']);
        } finally {
            @unlink($scriptFile);
        }
    }

    public function testUnexpectedLegacyLookupReturnTypeFailsRetryablyInsteadOfAuthoritativeMiss(): void
    {
        $env = $this->makeSpaceEnvironment(tablePrefix: 'sp1');
        $spaceId = SpaceId::from('default');
        $human = ActorRef::of(ActorRef::USER, '00000000-0000-4000-8000-000000000001');
        $snapshot = $this->makeMessageSnapshot(self::MESSAGE_UUID, $human);
        $this->seedOpenSource($env, $snapshot);
        $bridgeAccess = $this->makeBridgeAccess($env, $snapshot);
        $messageReader = ($env['messageReader'])($snapshot);
        $guard = AgentRouteGuard::forSpace(
            transactions: $env['transactions'],
            spaces: $env['spaces'],
            actors: $env['actors'],
            scope: $env['scope'],
            inbox: $env['inbox'],
            selection: $env['selection'],
            messages: $messageReader,
            lifecycle: $env['lifecycle'],
            access: $bridgeAccess,
        );

        $legacyEventId = 'evt-n3-bad-return-001';
        $legacyPayload = [
            'version' => 1,
            'tenant' => null,
            'origin' => 'default',
            'space' => 'default',
            'event_id' => $legacyEventId,
            'family' => 'message.created',
            'source' => ['owner' => 'chatom', 'id' => self::MESSAGE_UUID, 'channel_id' => self::CHANNEL_ID],
            'revision' => 1,
            'assistant' => self::BOT_ID,
            'destination_revision' => 'policy-v1',
            'audience_policy' => 'agentools.initial-text.v1',
        ];
        $decoded = IncomingInput::fromArray($legacyPayload);
        $record = new DeliveryRecord(
            deliveryId: DeliveryId::from('01945c00-0000-7000-8000-000000002501'),
            source: DeliverySource::event($legacyEventId),
            sourceEventId: $legacyEventId,
            space: $spaceId,
            key: IncomingConsumer::KEY,
            destinationKey: $decoded->legacyKey(),
            version: 1,
            attempt: 1,
            payload: $legacyPayload,
            scope: [],
        );

        $acceptCalls = 0;
        $countingInbox = new class($acceptCalls) implements IncomingInbox
        {
            public function __construct(private int &$acceptCalls) {}

            public function findLegacyAcceptance(IncomingInput $input): mixed
            {
                return false;
            }

            public function accept(IncomingInput $input): InboxAcceptance
            {
                $this->acceptCalls++;

                return new InboxAcceptance($input->key(), $input->hash(), $input->key(), 'turn-1');
            }
        };

        // 1) Provider-bound lookup returning false (not literal null) MUST fail retryably even when fenced.
        $app = new Application;
        (new TranscriptServiceProvider($app))->register();
        $app->instance(IncomingInbox::class, $countingInbox);
        $app->instance(IncomingDelivery::LEGACY_RECONCILER_BINDING, static fn (IncomingInput $i): mixed => false);
        $app->instance(IncomingDelivery::LEGACY_WRITERS_FENCED_BINDING, true);
        $app->instance(BridgeAccess::class, $bridgeAccess);
        $app->instance(MessageSnapshotReader::class, $messageReader);
        $app->instance(ActorDirectory::class, $env['actors']);
        $app->instance(AgentRouteGuard::class, $guard);
        /** @var IncomingDelivery $providerHandler */
        $providerHandler = $app->make(IncomingDelivery::class);

        $reason1 = null;
        try {
            $providerHandler->deliver($record);
        } catch (BridgeFailure $failure) {
            $reason1 = $failure->reason;
        }
        self::assertSame('LEGACY_RECEIPT_LOOKUP_UNAVAILABLE', $reason1);
        self::assertSame(0, $acceptCalls);

        // 2) Inbox findLegacyAcceptance() returning false (not literal null) MUST also fail retryably even when fenced.
        $inboxHandler = new IncomingDelivery($countingInbox, $bridgeAccess, $messageReader, $env['actors'], $guard, legacyWritersFenced: true);
        $reason2 = null;
        try {
            $inboxHandler->deliver($record);
        } catch (BridgeFailure $failure) {
            $reason2 = $failure->reason;
        }
        self::assertSame('LEGACY_RECEIPT_LOOKUP_UNAVAILABLE', $reason2);
        self::assertSame(0, $acceptCalls);
    }

    public function testLegacyV1CustomAgentQueuedDeliveryIsSuppressedWithZeroTurns(): void
    {
        $env = $this->makeSpaceEnvironment(
            tablePrefix: 'sp1',
            actorKinds: [
                ActorRef::USER => ActorKind::Human,
                AssistantProvider::TYPE => ActorKind::Agent,
                'support_agent' => ActorKind::Agent,
            ],
        );
        $spaceId = SpaceId::from('default');
        $customBot = ActorRef::of('support_agent', '00000000-0000-4000-8000-000000000077');
        $botSnapshot = $this->makeMessageSnapshot(self::MESSAGE_UUID, $customBot);
        $this->seedOpenSource($env, $botSnapshot);
        $bridgeAccess = $this->makeBridgeAccess($env, $botSnapshot);
        $messageReader = ($env['messageReader'])($botSnapshot);
        $guard = AgentRouteGuard::forSpace(
            transactions: $env['transactions'],
            spaces: $env['spaces'],
            actors: $env['actors'],
            scope: $env['scope'],
            inbox: $env['inbox'],
            selection: $env['selection'],
            messages: $messageReader,
            lifecycle: $env['lifecycle'],
            access: $bridgeAccess,
        );

        $legacyEventId = 'evt-legacy-custom-bot-001';
        $legacyPayload = [
            'version' => 1,
            'tenant' => null,
            'origin' => 'default',
            'space' => 'default',
            'event_id' => $legacyEventId,
            'family' => 'message.created',
            'source' => ['owner' => 'chatom', 'id' => self::MESSAGE_UUID, 'channel_id' => self::CHANNEL_ID],
            'revision' => 1,
            'assistant' => self::BOT_ID,
            'destination_revision' => 'policy-v1',
            'audience_policy' => 'agentools.initial-text.v1',
        ];
        $legacyKey = IncomingInput::fromArray($legacyPayload)->legacyKey();

        $handler = new IncomingDelivery($env['inbox'], $bridgeAccess, $messageReader, $env['actors'], $guard);
        $record = new DeliveryRecord(
            deliveryId: DeliveryId::from('01945c00-0000-7000-8000-000000002101'),
            source: DeliverySource::event($legacyEventId),
            sourceEventId: $legacyEventId,
            space: $spaceId,
            key: IncomingConsumer::KEY,
            destinationKey: $legacyKey,
            version: 1,
            attempt: 1,
            payload: $legacyPayload,
            scope: [],
        );

        $result = $handler->deliver($record);
        self::assertSame('cancelled', $result->outcome->value);
        self::assertSame('BOT_SOURCE_SUPPRESSED', $result->reason);
        self::assertSame(0, (int) $env['pdo']->query('SELECT COUNT(*) FROM agt_turns')->fetchColumn());

        // Also suppress a human-authored v1 message whose trusted stored chatom.agent.depth exceeds maxBotHops.
        $human = ActorRef::of(ActorRef::USER, '00000000-0000-4000-8000-000000000001');
        $deepMessageUuid = '00000000-0000-4000-8000-000000000333';
        $deepSnapshot = $this->makeMessageSnapshot($deepMessageUuid, $human);
        $this->seedOpenSource($env, $deepSnapshot);
        $messagesTable = $env['space']->table('messages');
        $env['connection']->table($messagesTable)->insert([
            'id' => $deepMessageUuid,
            'extra_data' => json_encode(['chatom.agent.depth' => 1], JSON_THROW_ON_ERROR),
        ]);
        $deepAccess = $this->makeBridgeAccess($env, $deepSnapshot);
        $deepReader = ($env['messageReader'])($deepSnapshot);
        $deepPayload = [
            ...$legacyPayload,
            'event_id' => 'evt-legacy-depth-002',
            'source' => ['owner' => 'chatom', 'id' => $deepMessageUuid, 'channel_id' => self::CHANNEL_ID],
        ];
        $deepKey = IncomingInput::fromArray($deepPayload)->legacyKey();
        $deepHandler = new IncomingDelivery($env['inbox'], $deepAccess, $deepReader, $env['actors'], $guard);
        $deepResult = $deepHandler->deliver(new DeliveryRecord(
            deliveryId: DeliveryId::from('01945c00-0000-7000-8000-000000002102'),
            source: DeliverySource::event('evt-legacy-depth-002'),
            sourceEventId: 'evt-legacy-depth-002',
            space: $spaceId,
            key: IncomingConsumer::KEY,
            destinationKey: $deepKey,
            version: 1,
            attempt: 1,
            payload: $deepPayload,
            scope: [],
        ));
        self::assertSame('cancelled', $deepResult->outcome->value);
        self::assertSame('BOT_SOURCE_SUPPRESSED', $deepResult->reason);
        self::assertSame(0, (int) $env['pdo']->query('SELECT COUNT(*) FROM agt_turns')->fetchColumn());
    }

    public function testTransientTrustedDepthLookupFailureBlocksLegacyDeliveryAndSuppressesOnRecovery(): void
    {
        $env = $this->makeSpaceEnvironment(tablePrefix: 'sp1');
        $spaceId = SpaceId::from('default');
        $human = ActorRef::of(ActorRef::USER, '00000000-0000-4000-8000-000000000001');
        $deepMessageUuid = '00000000-0000-4000-8000-000000000444';
        $deepSnapshot = $this->makeMessageSnapshot($deepMessageUuid, $human);
        $this->seedOpenSource($env, $deepSnapshot);

        $messagesTable = $env['space']->table('messages');
        $env['connection']->table($messagesTable)->insert([
            'id' => $deepMessageUuid,
            'extra_data' => json_encode(['chatom.agent.depth' => 1], JSON_THROW_ON_ERROR),
        ]);

        // Inject a transient storage failure specifically on the authoritative extra_data lookup.
        $failDepthRead = true;
        $flakyTransactions = new class($env['transactions'], $env['connection'], $failDepthRead) implements SpaceTransactions
        {
            public function __construct(
                private SpaceTransactions $inner,
                private Connection $connection,
                private bool &$failDepthRead,
            ) {}

            public function run(SpaceId $space, Closure $work): mixed
            {
                return $this->inner->run($space, $work);
            }

            public function afterCommit(SpaceId $space, Closure $callback): void
            {
                $this->inner->afterCommit($space, $callback);
            }

            public function connection(SpaceId $space): Connection
            {
                if ($this->failDepthRead) {
                    throw new RuntimeException('Simulated transient extra_data depth read failure');
                }

                return $this->connection;
            }

            public function schema(SpaceId $space): Builder
            {
                return $this->inner->schema($space);
            }

            public function assertSame(SpaceId $space, Model $model): void {}
        };

        $deepAccess = $this->makeBridgeAccess($env, $deepSnapshot);
        $deepReader = ($env['messageReader'])($deepSnapshot);
        $guard = AgentRouteGuard::forSpace(
            transactions: $flakyTransactions,
            spaces: $env['spaces'],
            actors: $env['actors'],
            scope: $env['scope'],
            inbox: $env['inbox'],
            selection: $env['selection'],
            messages: $deepReader,
            maxBotHops: 0,
            lifecycle: $env['lifecycle'],
            access: $deepAccess,
        );

        $legacyEventId = 'evt-legacy-depth-fault-001';
        $legacyPayload = [
            'version' => 1,
            'tenant' => null,
            'origin' => 'default',
            'space' => 'default',
            'event_id' => $legacyEventId,
            'family' => 'message.created',
            'source' => ['owner' => 'chatom', 'id' => $deepMessageUuid, 'channel_id' => self::CHANNEL_ID],
            'revision' => 1,
            'assistant' => self::BOT_ID,
            'destination_revision' => 'policy-v1',
            'audience_policy' => 'agentools.initial-text.v1',
        ];
        $legacyKey = IncomingInput::fromArray($legacyPayload)->legacyKey();
        $record = new DeliveryRecord(
            deliveryId: DeliveryId::from('01945c00-0000-7000-8000-000000002201'),
            source: DeliverySource::event($legacyEventId),
            sourceEventId: $legacyEventId,
            space: $spaceId,
            key: IncomingConsumer::KEY,
            destinationKey: $legacyKey,
            version: 1,
            attempt: 1,
            payload: $legacyPayload,
            scope: [],
        );

        $app = new Application;
        (new TranscriptServiceProvider($app))->register();
        $app->instance(IncomingInbox::class, $env['inbox']);
        $app->instance(BridgeAccess::class, $deepAccess);
        $app->instance(MessageSnapshotReader::class, $deepReader);
        $app->instance(ActorDirectory::class, $env['actors']);
        $app->instance(AgentRouteGuard::class, $guard);
        /** @var IncomingDelivery $handler */
        $handler = $app->make(IncomingDelivery::class);

        // 1) During transient depth-read failure, legacy delivery MUST fail retryably with BOT_DEPTH_STORE_UNAVAILABLE and 0 Turns.
        $depthFailureThrown = false;
        try {
            $handler->deliver($record);
        } catch (BridgeFailure $failure) {
            $depthFailureThrown = $failure->reason === 'BOT_DEPTH_STORE_UNAVAILABLE';
        }
        self::assertTrue($depthFailureThrown, 'Failed authoritative depth read must throw retryable BOT_DEPTH_STORE_UNAVAILABLE.');
        self::assertSame(0, (int) $env['pdo']->query('SELECT COUNT(*) FROM agt_turns')->fetchColumn());

        // 2) Shared production eligibility helper (used by IncomingConsumer) must propagate the same retryable failure.
        $consumer = new IncomingConsumer(
            $env['selection'],
            $deepReader,
            $env['deliveries'],
            $env['scope'],
            $env['lifecycle'],
            $guard,
            $env['actors'],
            maxBotHops: 0,
        );
        $outboxRecord = $this->makeCoreOutboxRecord($legacyEventId, $deepMessageUuid, $human);
        $consumerDepthFailure = false;
        try {
            $consumer->resolveTriggers($env['space'], $outboxRecord);
        } catch (BridgeFailure $failure) {
            $consumerDepthFailure = $failure->reason === 'BOT_DEPTH_STORE_UNAVAILABLE';
        }
        self::assertTrue($consumerDepthFailure, 'IncomingConsumer must propagate BOT_DEPTH_STORE_UNAVAILABLE on depth-read failure.');

        // 3) Once storage recovers, the depth-exceeded source is cancelled with BOT_SOURCE_SUPPRESSED and 0 Turns.
        $failDepthRead = false;
        $recoveredResult = $handler->deliver($record);
        self::assertSame('cancelled', $recoveredResult->outcome->value);
        self::assertSame('BOT_SOURCE_SUPPRESSED', $recoveredResult->reason);
        self::assertSame(0, (int) $env['pdo']->query('SELECT COUNT(*) FROM agt_turns')->fetchColumn());
        self::assertSame([], $consumer->resolveTriggers($env['space'], $outboxRecord));

        // 4) Successfully established absence of depth metadata (NULL or JSON literal 'null' extra_data) preserves zero-depth eligibility.
        $cleanMessageUuid = '00000000-0000-4000-8000-000000000445';
        $cleanSnapshot = $this->makeMessageSnapshot($cleanMessageUuid, $human);
        $this->seedOpenSource($env, $cleanSnapshot);
        $env['connection']->table($messagesTable)->insert([
            'id' => $cleanMessageUuid,
            'extra_data' => null,
        ]);
        self::assertFalse($guard->isSourceSuppressedByBotPolicy($spaceId, $cleanSnapshot, $env['actors']));

        $jsonNullUuid = '00000000-0000-4000-8000-000000000446';
        $jsonNullSnapshot = $this->makeMessageSnapshot($jsonNullUuid, $human);
        $this->seedOpenSource($env, $jsonNullSnapshot);
        $env['connection']->table($messagesTable)->insert([
            'id' => $jsonNullUuid,
            'extra_data' => 'null',
        ]);
        self::assertFalse($guard->isSourceSuppressedByBotPolicy($spaceId, $jsonNullSnapshot, $env['actors']));
    }

    public function testCaptureStorageFailuresPropagateAsRetryableAndSucceedOnRetry(): void
    {
        $env = $this->makeSpaceEnvironment(tablePrefix: 'sp1');
        $spaceId = SpaceId::from('default');
        $human = ActorRef::of(ActorRef::USER, '00000000-0000-4000-8000-000000000001');
        $snapshot = $this->makeMessageSnapshot(self::MESSAGE_UUID, $human);
        $bridgeAccess = $this->makeBridgeAccess($env, $snapshot);

        $failOnRouteLookup = false;
        $failOnBindingLookup = false;
        $flakyTransactions = new class($env['transactions'], $env['connection'], $failOnRouteLookup, $failOnBindingLookup) implements SpaceTransactions
        {
            private int $calls = 0;

            public function __construct(
                private SpaceTransactions $inner,
                private Connection $realConnection,
                private bool &$failOnRoute,
                private bool &$failOnBinding,
            ) {}

            public function run(SpaceId $space, Closure $work): mixed
            {
                return $this->inner->run($space, $work);
            }

            public function afterCommit(SpaceId $space, Closure $callback): void
            {
                $this->inner->afterCommit($space, $callback);
            }

            public function connection(SpaceId $space): Connection
            {
                $this->calls++;
                if ($this->failOnRoute && $this->calls === 1) {
                    $this->failOnRoute = false;

                    throw new RuntimeException('Simulated transient route store disconnect');
                }
                if ($this->failOnBinding && $this->calls === 3) {
                    // Calls in handle(): 1=routeFor, 2=resolveAgentDepth, 3=findCaptureBinding.
                    $this->failOnBinding = false;

                    throw new RuntimeException('Simulated transient binding store disconnect');
                }

                return $this->realConnection;
            }

            public function resetCalls(): void
            {
                $this->calls = 0;
            }

            public function schema(SpaceId $space): Builder
            {
                return $this->inner->schema($space);
            }

            public function assertSame(SpaceId $space, Model $model): void {}
        };

        $guard = AgentRouteGuard::forSpace(
            transactions: $flakyTransactions,
            spaces: $env['spaces'],
            actors: $env['actors'],
            scope: $env['scope'],
            inbox: $env['inbox'],
            selection: $env['selection'],
            messages: ($env['messageReader'])($snapshot),
            lifecycle: $env['lifecycle'],
            access: $bridgeAccess,
        );
        $guard->assign(self::BOT_ID, self::CHANNEL_ID, AgentRouteGuard::ROUTE_CAPTURE, $spaceId);
        self::assertTrue($guard->shouldTrigger($this->makeAgentTrigger($human, self::MESSAGE_UUID)));

        $invocation = new AgentInvocation(
            tenant: null,
            space: $spaceId,
            channel: ChannelId::from(self::CHANNEL_ID),
            message: new AgentMessageSnapshot(
                id: MessageId::from(self::MESSAGE_UUID),
                sender: $human,
                content: MessageDocument::fromPlainText('Hello assistant'),
                position: 1,
                revision: 1,
            ),
            agent: ActorRef::of(AssistantProvider::TYPE, self::BOT_ID),
            handlerKey: AgentRouteGuard::CAPTURE_HANDLER_KEY,
            handlerVersion: 1,
            invocationKey: 'inv-flaky-storage-1',
            channelType: 'messaging',
            depth: 0,
        );

        // 1) Transient route lookup failure MUST throw retryable ROUTE_STORE_UNAVAILABLE (never silently succeed).
        $flakyTransactions->resetCalls();
        $failOnRouteLookup = true;
        $routeFailureThrown = false;
        try {
            $guard->handle($invocation, $this->makeNoopReply());
        } catch (BridgeFailure $failure) {
            $routeFailureThrown = $failure->reason === 'ROUTE_STORE_UNAVAILABLE';
        }
        self::assertTrue($routeFailureThrown);
        self::assertSame(0, (int) $env['pdo']->query('SELECT COUNT(*) FROM agt_turns')->fetchColumn());

        // 2) Transient capture-binding lookup failure MUST throw retryable CAPTURE_BINDING_STORE_UNAVAILABLE.
        $flakyTransactions->resetCalls();
        $failOnBindingLookup = true;
        $bindingFailureThrown = false;
        try {
            $guard->handle($invocation, $this->makeNoopReply());
        } catch (BridgeFailure $failure) {
            $bindingFailureThrown = $failure->reason === 'CAPTURE_BINDING_STORE_UNAVAILABLE';
        }
        self::assertTrue($bindingFailureThrown);
        self::assertSame(0, (int) $env['pdo']->query('SELECT COUNT(*) FROM agt_turns')->fetchColumn());

        // 3) Clean retry admits the Turn successfully!
        $flakyTransactions->resetCalls();
        $guard->handle($invocation, $this->makeNoopReply());
        self::assertSame(1, (int) $env['pdo']->query('SELECT COUNT(*) FROM agt_turns')->fetchColumn());
    }

    public function testCommittedReceiptReplayVerifiesDestinationAvailabilityAndPreservesCreationRevision(): void
    {
        $env = $this->makeSpaceEnvironment(tablePrefix: 'sp1');
        $env['connection']->commit();
        $spaceId = SpaceId::from('default');
        $human = ActorRef::of(ActorRef::USER, '00000000-0000-4000-8000-000000000001');
        $snapshot = $this->makeMessageSnapshot(self::MESSAGE_UUID, $human);
        $env['connection']->beginTransaction();
        $this->seedOpenSource($env, $snapshot);
        $env['connection']->commit();
        $access = $this->makeBridgeAccess($env, $snapshot);
        $ownerGate = new class implements OwnerDeliveryGate
        {
            public function assertCurrent(DeliveryIntent $intent, string $fence): void {}
        };
        $response = ResponseIdentity::fromArray([
            'assistant_ref' => self::BOT_ID,
            'session_ref' => 'session-avail-1',
            'turn_ref' => 'turn-avail-1',
            'response_version' => 1,
            'state' => 'final',
            'supersedes' => null,
        ]);
        $input = $this->makeIncomingInput($spaceId, self::CHANNEL_ID, self::MESSAGE_UUID);

        // Exercise both space-backed and standalone PDO receipt backends.
        foreach (['space', 'pdo'] as $mode) {
            $messages = $this->makeCompositeUniqueMessagesStore();
            if ($mode === 'space') {
                $delivery = OutgoingDelivery::forSpace($messages, $ownerGate, $access, $env['transactions'], $env['spaces']);
            } else {
                $pdo = new PDO('sqlite::memory:');
                $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $delivery = OutgoingDelivery::fromPdo($messages, $ownerGate, $access, $pdo);
            }
            $publisher = new TextResponsePublisher($delivery);
            $deliveryId = 'delivery-avail-'.$mode;

            $created = $publisher->publishText(
                deliveryId: $deliveryId,
                tenant: null,
                space: $spaceId,
                destination: ChannelId::from(self::CHANNEL_ID),
                responseRef: 'resp-avail-'.$mode,
                response: $response,
                body: 'Persisted response '.$mode,
                input: $input,
                policyRevision: 'policy-v1',
                fence: 'fence-avail-1',
            );
            self::assertSame(ReceiptCode::Created, $created['receipt']);
            self::assertSame(1, $created['revision']);

            // Destination still exists even after its current mutable revision advances to 5 -> replay succeeds preserving creation revision 1.
            $messages->bumpRevision($created['message_id'], 5);
            $replayed = $publisher->publishText(
                deliveryId: $deliveryId,
                tenant: null,
                space: $spaceId,
                destination: ChannelId::from(self::CHANNEL_ID),
                responseRef: 'resp-avail-'.$mode,
                response: $response,
                body: 'Persisted response '.$mode,
                input: $input,
                policyRevision: 'policy-v1',
                fence: 'fence-avail-1',
            );
            self::assertSame(ReceiptCode::Replayed, $replayed['receipt']);
            self::assertSame($created['message_id'], $replayed['message_id']);
            self::assertSame(1, $replayed['revision']);
            self::assertSame(1, $messages->sendCalls);

            // Remove the destination message -> replay MUST fail with DELIVERY_UNKNOWN and never resend or release key.
            $messages->removeMessage($created['message_id']);
            $unknownThrown = false;
            try {
                $publisher->publishText(
                    deliveryId: $deliveryId,
                    tenant: null,
                    space: $spaceId,
                    destination: ChannelId::from(self::CHANNEL_ID),
                    responseRef: 'resp-avail-'.$mode,
                    response: $response,
                    body: 'Persisted response '.$mode,
                    input: $input,
                    policyRevision: 'policy-v1',
                    fence: 'fence-avail-1',
                );
            } catch (BridgeFailure $failure) {
                $unknownThrown = $failure->reason === 'DELIVERY_UNKNOWN';
            }
            self::assertTrue($unknownThrown, "Mode [{$mode}] must return DELIVERY_UNKNOWN when destination is unavailable.");
            self::assertSame(1, $messages->sendCalls, 'Unavailable destination must never trigger regeneration or resend.');

            // Existing delivery key remains pinned (changed payload still conflicts).
            $conflictThrown = false;
            try {
                $publisher->publishText(
                    deliveryId: $deliveryId,
                    tenant: null,
                    space: $spaceId,
                    destination: ChannelId::from(self::CHANNEL_ID),
                    responseRef: 'resp-avail-'.$mode,
                    response: $response,
                    body: 'Conflicting mutated body '.$mode,
                    input: $input,
                    policyRevision: 'policy-v1',
                    fence: 'fence-avail-1',
                );
            } catch (BridgeFailure $failure) {
                $conflictThrown = $failure->reason === 'DELIVERY_PAYLOAD_CONFLICT';
            }
            self::assertTrue($conflictThrown, "Mode [{$mode}] must never release delivery key after destination removal.");
        }
    }

    public function testSpaceTransactionPostCommitExceptionTranslatesToDeliveryUnknown(): void
    {
        $env = $this->makeSpaceEnvironment(tablePrefix: 'sp1');
        $env['connection']->commit();
        $spaceId = SpaceId::from('default');
        $human = ActorRef::of(ActorRef::USER, '00000000-0000-4000-8000-000000000001');
        $snapshot = $this->makeMessageSnapshot(self::MESSAGE_UUID, $human);
        $env['connection']->beginTransaction();
        $this->seedOpenSource($env, $snapshot);
        $env['connection']->commit();
        $access = $this->makeBridgeAccess($env, $snapshot);
        $ownerGate = new class implements OwnerDeliveryGate
        {
            public function assertCurrent(DeliveryIntent $intent, string $fence): void {}
        };
        $messages = $this->makeCompositeUniqueMessagesStore();

        $throwPostCommitOnce = true;
        $postCommitFaultTransactions = new class($env['transactions'], $throwPostCommitOnce) implements SpaceTransactions
        {
            public function __construct(private SpaceTransactions $inner, private bool &$throwOnce) {}

            public function run(SpaceId $space, Closure $work): mixed
            {
                $result = $this->inner->run($space, $work);
                if ($this->throwOnce) {
                    $this->throwOnce = false;

                    throw new RuntimeException('Simulated post-commit callback failure');
                }

                return $result;
            }

            public function afterCommit(SpaceId $space, Closure $callback): void
            {
                $this->inner->afterCommit($space, $callback);
            }

            public function connection(SpaceId $space): Connection
            {
                return $this->inner->connection($space);
            }

            public function schema(SpaceId $space): Builder
            {
                return $this->inner->schema($space);
            }

            public function assertSame(SpaceId $space, Model $model): void {}
        };

        $publisher = new TextResponsePublisher(
            OutgoingDelivery::forSpace($messages, $ownerGate, $access, $postCommitFaultTransactions, $env['spaces']),
        );
        $response = ResponseIdentity::fromArray([
            'assistant_ref' => self::BOT_ID,
            'session_ref' => 'session-postcommit-1',
            'turn_ref' => 'turn-postcommit-1',
            'response_version' => 1,
            'state' => 'final',
            'supersedes' => null,
        ]);
        $input = $this->makeIncomingInput($spaceId, self::CHANNEL_ID, self::MESSAGE_UUID);

        // First attempt commits destination + receipt, then post-commit exception MUST translate to BridgeFailure('DELIVERY_UNKNOWN').
        $translated = false;
        try {
            $publisher->publishText(
                deliveryId: 'delivery-postcommit-1',
                tenant: null,
                space: $spaceId,
                destination: ChannelId::from(self::CHANNEL_ID),
                responseRef: 'resp-postcommit-1',
                response: $response,
                body: 'Committed before post-commit fault',
                input: $input,
                policyRevision: 'policy-v1',
                fence: 'fence-postcommit-1',
            );
        } catch (BridgeFailure $failure) {
            $translated = $failure->reason === 'DELIVERY_UNKNOWN';
        }
        self::assertTrue($translated, 'Post-commit SpaceTransactions::run() exception must translate to DELIVERY_UNKNOWN.');
        self::assertCount(1, $messages->stored);
        self::assertSame(1, $messages->sendCalls);

        // Retry reconciles the committed receipt cleanly without resending.
        $recovered = $publisher->publishText(
            deliveryId: 'delivery-postcommit-1',
            tenant: null,
            space: $spaceId,
            destination: ChannelId::from(self::CHANNEL_ID),
            responseRef: 'resp-postcommit-1',
            response: $response,
            body: 'Committed before post-commit fault',
            input: $input,
            policyRevision: 'policy-v1',
            fence: 'fence-postcommit-1',
        );
        self::assertSame(ReceiptCode::Replayed, $recovered['receipt']);
        self::assertSame($messages->stored[0]->id->value, $recovered['message_id']);
        self::assertSame(1, $recovered['revision']);
        self::assertSame(1, $messages->sendCalls);

        // Second scenario: a typed BridgeFailure raised AFTER transaction completion (e.g. after-commit callback)
        // MUST also translate into DELIVERY_UNKNOWN rather than escaping as an ordinary rejection.
        $throwBridgeFailurePostCommitOnce = true;
        $typedFaultTransactions = new class($env['transactions'], $throwBridgeFailurePostCommitOnce) implements SpaceTransactions
        {
            public function __construct(private SpaceTransactions $inner, private bool &$throwOnce) {}

            public function run(SpaceId $space, Closure $work): mixed
            {
                $result = $this->inner->run($space, $work);
                if ($this->throwOnce) {
                    $this->throwOnce = false;

                    throw new BridgeFailure('OWNER_UNAVAILABLE');
                }

                return $result;
            }

            public function afterCommit(SpaceId $space, Closure $callback): void
            {
                $this->inner->afterCommit($space, $callback);
            }

            public function connection(SpaceId $space): Connection
            {
                return $this->inner->connection($space);
            }

            public function schema(SpaceId $space): Builder
            {
                return $this->inner->schema($space);
            }

            public function assertSame(SpaceId $space, Model $model): void {}
        };

        $typedPublisher = new TextResponsePublisher(
            OutgoingDelivery::forSpace($messages, $ownerGate, $access, $typedFaultTransactions, $env['spaces']),
        );
        $typedTranslated = null;
        try {
            $typedPublisher->publishText(
                deliveryId: 'delivery-postcommit-typed-1',
                tenant: null,
                space: $spaceId,
                destination: ChannelId::from(self::CHANNEL_ID),
                responseRef: 'resp-postcommit-typed-1',
                response: $response,
                body: 'Committed before typed post-commit BridgeFailure',
                input: $input,
                policyRevision: 'policy-v1',
                fence: 'fence-postcommit-typed-1',
            );
        } catch (BridgeFailure $failure) {
            $typedTranslated = $failure->reason;
        }
        self::assertSame('DELIVERY_UNKNOWN', $typedTranslated, 'Post-commit BridgeFailure must translate to DELIVERY_UNKNOWN.');
        self::assertCount(2, $messages->stored);
        self::assertSame(2, $messages->sendCalls);

        // Identical retry recovers the committed receipt without a second send.
        $typedRecovered = $typedPublisher->publishText(
            deliveryId: 'delivery-postcommit-typed-1',
            tenant: null,
            space: $spaceId,
            destination: ChannelId::from(self::CHANNEL_ID),
            responseRef: 'resp-postcommit-typed-1',
            response: $response,
            body: 'Committed before typed post-commit BridgeFailure',
            input: $input,
            policyRevision: 'policy-v1',
            fence: 'fence-postcommit-typed-1',
        );
        self::assertSame(ReceiptCode::Replayed, $typedRecovered['receipt']);
        self::assertSame($messages->stored[1]->id->value, $typedRecovered['message_id']);
        self::assertSame(1, $typedRecovered['revision']);
        self::assertSame(2, $messages->sendCalls);

        // Control: known pre-completion BridgeFailure inside the transaction (payload conflict) is preserved unchanged.
        $conflictReason = null;
        try {
            $typedPublisher->publishText(
                deliveryId: 'delivery-postcommit-typed-1',
                tenant: null,
                space: $spaceId,
                destination: ChannelId::from(self::CHANNEL_ID),
                responseRef: 'resp-postcommit-typed-1',
                response: $response,
                body: 'Mutated conflicting payload',
                input: $input,
                policyRevision: 'policy-v1',
                fence: 'fence-postcommit-typed-1',
            );
        } catch (BridgeFailure $failure) {
            $conflictReason = $failure->reason;
        }
        self::assertSame('DELIVERY_PAYLOAD_CONFLICT', $conflictReason);
    }

    /**
     * @param  array<string, ActorKind>  $actorKinds
     * @return array<string, mixed>
     */
    private function makeSpaceEnvironment(string $tablePrefix = 'sp1', array $actorKinds = []): array
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $connection = new SQLiteConnection($pdo, ':memory:', '', ['driver' => 'sqlite']);

        $step = new AgentRoutesSchema;
        $schemaSpace = new SchemaSpace(
            id: 'default',
            isDefault: true,
            connection: 'sqlite',
            connectionPrefix: '',
            idStrategy: IdStrategy::Uuid7,
            tablePrefix: $tablePrefix,
        );
        $spaceSchema = SpaceSchemaFactory::make(
            space: $schemaSpace,
            component: $step->id(),
            owned: $step->tables(),
            referenceable: $step->tables(),
            writer: new LiveSchemaWriter($connection),
            step: AgentRoutesSchema::STEP_ID,
        );
        $step->up($spaceSchema);

        $coreSpaceSchema = SpaceSchemaFactory::make(
            space: $schemaSpace,
            component: 'core',
            owned: ['outbox', 'outbox_deliveries'],
            referenceable: ['outbox', 'outbox_deliveries'],
            writer: new LiveSchemaWriter($connection),
            step: 'test_core_outbox',
        );
        (new CreateOutbox)->up($coreSpaceSchema);
        (new CreateOutboxDeliveries)->up($coreSpaceSchema);

        // Create lifecycle tables + messages extra_data table + agt_turns table on the same SQLite DB.
        $sourcesTable = $schemaSpace->table('agentools_sources');
        $messagesTable = $schemaSpace->table('messages');
        $pdo->exec("CREATE TABLE {$sourcesTable} (source_key TEXT PRIMARY KEY, watermark INTEGER NOT NULL, admitted INTEGER NOT NULL, closed INTEGER NOT NULL, purged INTEGER NOT NULL)");
        $pdo->exec("CREATE TABLE {$messagesTable} (id TEXT PRIMARY KEY, extra_data TEXT NULL)");
        $pdo->exec(<<<'SQL'
CREATE TABLE agt_turns (
    turn_id INTEGER PRIMARY KEY AUTOINCREMENT,
    source_key TEXT NOT NULL UNIQUE,
    payload_hash TEXT NOT NULL,
    bot_id TEXT NOT NULL,
    conversation_key TEXT NOT NULL,
    trigger_key TEXT NOT NULL,
    UNIQUE (bot_id, conversation_key, trigger_key)
);
SQL);

        $space = new Space(id: 'default', idStrategy: 'uuid7', tablePrefix: $tablePrefix, connection: 'sqlite');
        $spaceId = SpaceId::from('default');

        $spaces = new class($space) implements SpaceDefinitions
        {
            public function __construct(private Space $space) {}

            public function get(SpaceId $id): Space
            {
                return $this->space;
            }

            public function all(): array
            {
                return [$this->space];
            }

            public function has(SpaceId $id): bool
            {
                return $id->value === $this->space->id();
            }

            public function default(): Space
            {
                return $this->space;
            }
        };

        $transactions = new class($connection) implements SpaceTransactions
        {
            public function __construct(private Connection $connection) {}

            public function run(SpaceId $space, Closure $work): mixed
            {
                return $this->connection->transaction($work);
            }

            public function afterCommit(SpaceId $space, Closure $callback): void
            {
                $callback();
            }

            public function connection(SpaceId $space): Connection
            {
                return $this->connection;
            }

            public function schema(SpaceId $space): Builder
            {
                return $this->connection->getSchemaBuilder();
            }

            public function assertSame(SpaceId $space, Model $model): void {}
        };

        $tenantContext = new class implements TenantContext
        {
            public function current(): ?TenantKey
            {
                return null;
            }
        };

        $scope = new BridgeScope($spaces, $tenantContext);

        $container = new Container;
        $graph = new CompiledPluginGraph(
            deliveries: [
                IncomingConsumer::KEY => new DeliveryDefinition(
                    IncomingConsumer::KEY,
                    IncomingDelivery::class,
                    IncomingInput::VERSION_CURRENT,
                    [IncomingInput::VERSION_LEGACY, IncomingInput::VERSION_CURRENT],
                ),
                SourceLifecycle::DELIVERY => new DeliveryDefinition(SourceLifecycle::DELIVERY, \AgenTools\Chatom\Lifecycle\InvalidationDelivery::class, 1, [1]),
            ],
        );
        $runtimeDefs = new RuntimeDefinitions(
            settings: [],
            spaces: new SpaceRegistry(['default' => $space]),
            capabilities: new CapabilityRegistry([]),
            digest: 'test',
            schema: [],
            unsafePaths: [],
            plugins: $graph,
        );
        $container->instance(RuntimeDefinitions::class, $runtimeDefs);
        $contributions = new PluginContributions($container);
        $container->instance(PluginContributions::class, $contributions);
        Container::setInstance($container);

        $deliveries = Closure::bind(
            static fn (): DeliveryWriter => new DeliveryWriter($transactions, $spaces, $contributions, $tenantContext),
            null,
            DeliveryWriter::class,
        )();
        $container->instance(DeliveryWriter::class, $deliveries);
        $outbox = new OutboxWriter($transactions, $spaces);

        $lifecycle = new SourceLifecycle($transactions, $spaces, $scope, $deliveries, $outbox);

        $kindMap = $actorKinds !== [] ? $actorKinds : [
            ActorRef::USER => ActorKind::Human,
            AssistantProvider::TYPE => ActorKind::Agent,
        ];
        $actors = new class($kindMap) implements ActorDirectory
        {
            /** @param array<string, ActorKind> $kinds */
            public function __construct(private array $kinds) {}

            public function resolve(ActorRef $ref): Actor
            {
                return new AssistantActor($ref->id, $ref->type);
            }

            public function resolveMany(array $refs): array
            {
                return [];
            }

            public function refOf(Actor $actor): ActorRef
            {
                return ActorRef::of(AssistantProvider::TYPE, $actor->getChatomId());
            }

            public function kindOf(ActorRef $ref): ActorKind
            {
                if (! isset($this->kinds[$ref->type])) {
                    throw new RuntimeException("Unknown actor provider [{$ref->type}].");
                }

                return $this->kinds[$ref->type];
            }

            public function authenticate(Request $request): ?ActorRef
            {
                return null;
            }
        };

        $botId = self::BOT_ID;
        $selection = new class($botId) implements IncomingSelection
        {
            public function __construct(private string $botId) {}

            public function targets(SpaceId $origin, MessageSnapshot $message): array
            {
                return [new IncomingTarget($this->botId, 'policy-v1')];
            }
        };

        $inbox = new class($pdo) implements IncomingInbox
        {
            public function __construct(private PDO $pdo) {}

            public function findLegacyAcceptance(IncomingInput $input): ?InboxAcceptance
            {
                $stmt = $this->pdo->prepare('SELECT turn_id, source_key, payload_hash FROM agt_turns WHERE source_key = :source_key LIMIT 1');
                $stmt->execute([':source_key' => $input->legacyKey()]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if (! is_array($row)) {
                    return null;
                }

                return new InboxAcceptance((string) $row['source_key'], (string) $row['payload_hash'], (string) $row['source_key'], 'turn-'.$row['turn_id']);
            }

            public function accept(IncomingInput $input): InboxAcceptance
            {
                $stmt = $this->pdo->prepare(
                    'INSERT OR IGNORE INTO agt_turns (source_key, payload_hash, bot_id, conversation_key, trigger_key)'
                    .' VALUES (:source_key, :payload_hash, :bot_id, :conversation_key, :trigger_key)',
                );
                $stmt->execute([
                    ':source_key' => $input->key(),
                    ':payload_hash' => $input->hash(),
                    ':bot_id' => $input->target->assistant,
                    ':conversation_key' => $input->source->channelId(),
                    ':trigger_key' => $input->triggerKey(),
                ]);

                $existing = $this->pdo->prepare('SELECT turn_id, payload_hash FROM agt_turns WHERE source_key = :source_key LIMIT 1');
                $existing->execute([':source_key' => $input->key()]);
                $row = $existing->fetch(PDO::FETCH_ASSOC);

                if (! is_array($row) || ! hash_equals((string) $row['payload_hash'], $input->hash())) {
                    throw new BridgeFailure('INPUT_PAYLOAD_CONFLICT');
                }

                return new InboxAcceptance($input->key(), $input->hash(), $input->key(), 'turn-'.$row['turn_id']);
            }
        };

        $messageReader = static fn (MessageSnapshot ...$snaps): MessageSnapshotReader => new class($snaps) implements MessageSnapshotReader
        {
            /** @var array<string, MessageSnapshot> */
            private array $byId = [];

            /** @param list<MessageSnapshot> $snaps */
            public function __construct(array $snaps)
            {
                foreach ($snaps as $snap) {
                    $this->byId[$snap->id->value] = $snap;
                }
            }

            public function find(SpaceId $space, MessageId $id): ?MessageSnapshot
            {
                return $this->byId[$id->value] ?? null;
            }

            public function findMany(SpaceId $space, array $ids): array
            {
                $found = [];
                foreach ($ids as $id) {
                    if (isset($this->byId[$id->value])) {
                        $found[] = $this->byId[$id->value];
                    }
                }

                return $found;
            }
        };

        // Keep an active transaction so SourceLifecycle::locked() succeeds inside consume().
        $connection->beginTransaction();

        return [
            'pdo' => $pdo,
            'connection' => $connection,
            'space' => $space,
            'spaceId' => $spaceId,
            'spaces' => $spaces,
            'transactions' => $transactions,
            'scope' => $scope,
            'deliveries' => $deliveries,
            'lifecycle' => $lifecycle,
            'actors' => $actors,
            'selection' => $selection,
            'inbox' => $inbox,
            'messageReader' => $messageReader,
        ];
    }

    /**
     * @param  array<string, mixed>  $env
     * @return list<array{deliveryId: string, key: string, destinationKey: string, payload: array<string, mixed>}>
     */
    private function stagedDeliveries(array $env): array
    {
        $rows = $env['connection']->table($env['space']->table('outbox_deliveries'))
            ->orderBy('id')
            ->get(['delivery_id', 'consumer_key', 'destination_key', 'payload']);

        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'deliveryId' => (string) $row->delivery_id,
                'key' => (string) $row->consumer_key,
                'destinationKey' => (string) $row->destination_key,
                'payload' => json_decode((string) $row->payload, true, flags: JSON_THROW_ON_ERROR),
            ];
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $env
     */
    private function makeIncomingConsumer(array &$env, MessageSnapshot $snapshot, AgentRouteGuard $guard): IncomingConsumer
    {
        return new IncomingConsumer(
            selection: $env['selection'],
            messages: ($env['messageReader'])($snapshot),
            deliveries: $env['deliveries'],
            scope: $env['scope'],
            lifecycle: $env['lifecycle'],
            routeGuard: $guard,
            actors: $env['actors'],
            maxBotHops: 0,
        );
    }

    /**
     * @param  array<string, mixed>  $env
     */
    private function seedOpenSource(array $env, MessageSnapshot $snapshot): void
    {
        $source = SourceReference::fromArray(['owner' => 'chatom', 'id' => $snapshot->id->value, 'channel_id' => $snapshot->channel->value]);
        $env['lifecycle']->admit($env['spaceId'], $source, $snapshot->revision);
    }

    /**
     * @param  array<string, mixed>  $env
     */
    private function makeBridgeAccess(array $env, MessageSnapshot ...$snapshots): BridgeAccess
    {
        $channelAccess = new class implements ChannelAccess
        {
            public function view(SpaceId $space, ChannelId $channel, ActorRef $actor): bool
            {
                return true;
            }

            public function decide(SpaceId $space, ChannelId $channel, ActorRef $actor, GrantableAction $action): AccessDecision
            {
                throw new LogicException('Not used.');
            }

            public function lock(OperationContext $context, ChannelId $channel): LockedChannel
            {
                throw new LogicException('Not used.');
            }

            public function reauthorize(OperationContext $context, LockedChannel $channel, ?GrantableAction $action, ChannelAccessIntent $intent = ChannelAccessIntent::Read): AuthorizedChannel
            {
                throw new LogicException('Not used.');
            }
        };

        $viewerReader = new class implements ViewerMessageReader
        {
            public function history(ViewerMessageHistory $query): Page
            {
                return new Page([], null);
            }

            public function visibilityOf(SpaceId $space, ActorRef $viewer, array $references): array
            {
                $result = [];
                foreach ($references as $ref) {
                    $result[$ref->message->value] = MessageReadVisibility::Visible;
                }

                return $result;
            }
        };

        $ownerVisibility = new class implements OwnerVisibility
        {
            public function visible(SpaceId $space, ActorRef $viewer, array $sources): array
            {
                $result = [];
                foreach ($sources as $source) {
                    $result[$source->key()] = true;
                }

                return $result;
            }
        };

        $assistants = new class implements AssistantDirectory
        {
            public function resolveMany(array $ids): array
            {
                $out = [];
                foreach ($ids as $id) {
                    $out[$id] = new AssistantActor($id, 'Assistant');
                }

                return $out;
            }
        };

        return new BridgeAccess(
            access: new SourceAccess($channelAccess, $viewerReader, $ownerVisibility),
            messages: ($env['messageReader'])(...$snapshots),
            assistants: $assistants,
            scope: $env['scope'],
            lifecycle: $env['lifecycle'],
        );
    }

    private function makeCompositeUniqueMessagesStore(): Messages
    {
        return new class implements Messages
        {
            /** @var list<MessageView> */
            public array $stored = [];

            /** @var array<string, array{view: MessageView, body: string}> */
            private array $byCompositeKey = [];

            public int $sendCalls = 0;

            /** @var (Closure(): void)|null */
            public ?Closure $onBeforeInsert = null;

            public bool $throwAfterInsertOnce = false;

            public function bumpRevision(string $messageId, int $newRevision): void
            {
                foreach ($this->stored as $index => $view) {
                    if ($view->id->value === $messageId) {
                        $this->stored[$index] = new MessageView(
                            id: $view->id,
                            channel: $view->channel,
                            sender: $view->sender,
                            type: $view->type,
                            status: $view->status,
                            content: $view->content,
                            body: $view->body,
                            silent: $view->silent,
                            replyTo: $view->replyTo,
                            parent: $view->parent,
                            reactions: $view->reactions,
                            clientMessageId: $view->clientMessageId,
                            position: $view->position,
                            revision: $newRevision,
                            extraData: $view->extraData,
                            nodes: $view->nodes,
                            contributions: $view->contributions,
                            extra: $view->extra,
                            editedAt: $view->editedAt,
                            createdAt: $view->createdAt,
                            updatedAt: $view->updatedAt,
                            senderKind: $view->senderKind,
                        );
                    }
                }
            }

            public function send(SendMessage $command): SendMessageResult
            {
                $this->sendCalls++;

                if ($this->onBeforeInsert instanceof Closure) {
                    ($this->onBeforeInsert)();
                }

                // Core Chatom composite uniqueness: (channel_id, sender_type, sender_id, client_message_id).
                $compositeKey = implode('|', [
                    $command->channel->value,
                    $command->sender->type,
                    $command->sender->id,
                    (string) $command->clientMessageId,
                ]);
                $body = json_encode($command->content->toArray(), JSON_THROW_ON_ERROR);

                if (isset($this->byCompositeKey[$compositeKey])) {
                    $existing = $this->byCompositeKey[$compositeKey];
                    if ($existing['body'] !== $body) {
                        throw ReceiptConflictException::forMessage('Composite receipt conflict');
                    }

                    // Core replay returns current state of the message (which may have a bumped revision).
                    $current = $existing['view'];
                    foreach ($this->stored as $stored) {
                        if ($stored->id->value === $existing['view']->id->value) {
                            $current = $stored;

                            break;
                        }
                    }

                    return new SendMessageResult($current, ReceiptCode::Replayed);
                }

                $now = new DateTimeImmutable('2026-12-14T12:00:00+00:00');
                $position = count($this->stored) + 1;
                $view = new MessageView(
                    id: MessageId::from(sprintf('00000000-0000-4000-8000-99999999%04d', $position)),
                    channel: $command->channel,
                    sender: $command->sender,
                    type: MessageType::Regular,
                    status: MessageStatus::Sent,
                    content: $command->content,
                    body: $body,
                    silent: false,
                    replyTo: $command->replyTo,
                    parent: null,
                    reactions: [],
                    clientMessageId: $command->clientMessageId,
                    position: $position,
                    revision: 1,
                    extraData: null,
                    nodes: [],
                    contributions: [],
                    extra: [],
                    editedAt: null,
                    createdAt: $now,
                    updatedAt: $now,
                    senderKind: ActorKind::Agent,
                );
                $this->stored[] = $view;
                $this->byCompositeKey[$compositeKey] = ['view' => $view, 'body' => $body];

                if ($this->throwAfterInsertOnce) {
                    $this->throwAfterInsertOnce = false;

                    throw new RuntimeException('Simulated network drop after destination commit');
                }

                return new SendMessageResult($view, ReceiptCode::Created);
            }

            public function edit(EditMessage $command): MessageView
            {
                throw new LogicException('Not used.');
            }

            public function delete(DeleteMessage $command): void
            {
                throw new LogicException('Not used.');
            }

            public function purge(PurgeMessage $command): void
            {
                throw new LogicException('Not used.');
            }

            public function removeMessage(string $messageId): void
            {
                $this->stored = array_values(array_filter(
                    $this->stored,
                    static fn (MessageView $view): bool => $view->id->value !== $messageId,
                ));
            }

            public function find(FindMessage $query): MessageView
            {
                foreach ($this->stored as $view) {
                    if ($view->id->value === $query->message->value) {
                        return $view;
                    }
                }

                throw MessageNotFoundException::forMessage("Unknown message [{$query->message->value}].");
            }

            public function findMany(FindMessages $query): array
            {
                return [];
            }

            public function history(MessageHistory $query): Page
            {
                return new Page([], null);
            }
        };
    }

    private function makeCoreOutboxRecord(string $eventId, string $messageUuid, ActorRef $sender): OutboxRecord
    {
        return new OutboxRecord(
            eventId: $eventId,
            event: 'message.created',
            payload: [
                'id' => $messageUuid,
                'channel_id' => self::CHANNEL_ID,
                'sender' => ['type' => $sender->type, 'id' => $sender->id],
                'type' => MessageType::Regular->value,
                'body' => 'Hello assistant',
                'client_message_id' => null,
                '__resource_revision' => 1,
                '__channel_position' => 1,
            ],
            topic: self::CHANNEL_ID,
        );
    }

    private function makeIncomingInput(SpaceId $spaceId, string $channelId, string $messageUuid): IncomingInput
    {
        return new IncomingInput(
            tenant: null,
            origin: $spaceId,
            space: $spaceId,
            eventId: 'evt-'.$messageUuid,
            family: 'message.created',
            source: SourceReference::fromArray(['owner' => 'chatom', 'id' => $messageUuid, 'channel_id' => $channelId]),
            revision: 1,
            target: new IncomingTarget(self::BOT_ID, 'policy-v1'),
        );
    }

    private function makeMessageSnapshot(string $uuid, ActorRef $sender, string $channelId = self::CHANNEL_ID): MessageSnapshot
    {
        $now = new DateTimeImmutable('2026-12-14T12:00:00+00:00');

        return new MessageSnapshot(
            id: MessageId::from($uuid),
            channel: ChannelId::from($channelId),
            sender: $sender,
            type: MessageType::Regular,
            status: MessageStatus::Sent,
            content: MessageDocument::fromPlainText('Hello assistant'),
            body: 'Hello assistant',
            silent: false,
            parent: null,
            threadRoot: null,
            replyTo: null,
            position: 1,
            revision: 1,
            createdAt: $now,
            updatedAt: $now,
            editedAt: null,
        );
    }

    private function makeAgentTrigger(
        ActorRef $sender,
        string $messageUuid,
        ActorKind $senderKind = ActorKind::Human,
        int $depth = 0,
        ?DateTimeImmutable $editedAt = null,
    ): AgentTrigger {
        $now = new DateTimeImmutable('2026-12-14T12:00:00+00:00');
        $view = new MessageView(
            id: MessageId::from($messageUuid),
            channel: ChannelId::from(self::CHANNEL_ID),
            sender: $sender,
            type: MessageType::Regular,
            status: MessageStatus::Sent,
            content: MessageDocument::fromPlainText('Hello assistant'),
            body: 'Hello assistant',
            silent: false,
            replyTo: null,
            parent: null,
            reactions: [],
            clientMessageId: null,
            position: 1,
            revision: $editedAt === null ? 1 : 2,
            extraData: $depth > 0 ? ['chatom.agent.depth' => $depth] : null,
            nodes: [],
            contributions: [],
            extra: [],
            editedAt: $editedAt,
            createdAt: $now,
            updatedAt: $now,
            senderKind: $senderKind,
        );

        return new AgentTrigger(
            space: SpaceId::from('default'),
            channel: ChannelId::from(self::CHANNEL_ID),
            message: $view,
            agent: ActorRef::of(AssistantProvider::TYPE, self::BOT_ID),
            channelType: 'messaging',
            depth: $depth,
        );
    }

    private function makeNoopReply(): DurableAgentReply
    {
        return new class implements DurableAgentReply
        {
            public function send(string $slot, MessageDocument $content): MessageId
            {
                return MessageId::from('00000000-0000-4000-8000-000000000999');
            }

            public function draft(string $slot, MessageDocument $content): MessageId
            {
                return MessageId::from('00000000-0000-4000-8000-000000000999');
            }

            public function revise(string $slot, string $changeKey, MessageDocument $content): MessageId
            {
                return MessageId::from('00000000-0000-4000-8000-000000000999');
            }

            public function completed(string $slot): ?MessageId
            {
                return null;
            }
        };
    }
}
