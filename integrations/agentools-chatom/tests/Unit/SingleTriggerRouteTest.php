<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Tests\Unit;

use AgenTools\Chatom\AssistantProvider;
use AgenTools\Chatom\Bridge\AgentRouteGuard;
use AgenTools\Chatom\Bridge\BridgeAccess;
use AgenTools\Chatom\Bridge\BridgeFailure;
use AgenTools\Chatom\Bridge\BridgeScope;
use AgenTools\Chatom\Bridge\IncomingConsumer;
use AgenTools\Chatom\Bridge\OutgoingDelivery;
use AgenTools\Chatom\Bridge\TextResponsePublisher;
use AgenTools\Chatom\Contracts\AssistantDirectory;
use AgenTools\Chatom\Contracts\IncomingSelection;
use AgenTools\Chatom\Contracts\OwnerDeliveryGate;
use AgenTools\Chatom\Contracts\OwnerVisibility;
use AgenTools\Chatom\Data\AssistantActor;
use AgenTools\Chatom\Data\DeliveryIntent;
use AgenTools\Chatom\Data\IncomingInput;
use AgenTools\Chatom\Data\IncomingTarget;
use AgenTools\Chatom\Data\ResponseIdentity;
use AgenTools\Chatom\Data\SourceReference;
use AgenTools\Chatom\Lifecycle\SourceLifecycle;
use AgenTools\Chatom\Schema\AgentRoutesSchema;
use AgenTools\Chatom\SourceAccess;
use AgenTools\Chatom\TranscriptPlugin;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Agents\Contracts\AgentTrigger;
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Authorization\Data\AccessDecision;
use Chatom\Authorization\Data\AuthorizedChannel;
use Chatom\Authorization\Data\LockedChannel;
use Chatom\Authorization\Enums\ChannelAccessIntent;
use Chatom\Channels\Contracts\GrantableAction;
use Chatom\Channels\Data\ChannelId;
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
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Exceptions\ReceiptConflictException;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Outbox\Data\OutboxRecord;
use Chatom\Outbox\DeliveryWriter;
use Chatom\Outbox\OutboxWriter;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\TenantKey;
use Chatom\Spaces\Space;
use Chatom\Support\Data\Page;
use Closure;
use Composer\Autoload\ClassLoader;
use DateTimeImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Builder;
use Illuminate\Database\SQLiteConnection;
use LogicException;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

foreach (ClassLoader::getRegisteredLoaders() as $loader) {
    $root = dirname(__DIR__, 4);
    $loader->addPsr4('AgenTools\\Chatom\\', $root.'/integrations/agentools-chatom/src/');
    $loader->addPsr4('AgenTools\\Chatom\\Tests\\', $root.'/integrations/agentools-chatom/tests/');
}

final class SingleTriggerRouteTest extends TestCase
{
    private const string BOT_ID = '00000000-0000-4000-8000-000000000010';

    private const string CHANNEL_ID = '00000000-0000-4000-8000-000000000020';

    private const string MESSAGE_UUID = '00000000-0000-4000-8000-000000000030';

    public function testRouteMutualExclusionBetweenOutboxAndCapture(): void
    {
        $guard = AgentRouteGuard::inMemory(maxBotHops: 0);
        $human = ActorRef::of(ActorRef::USER, '00000000-0000-4000-8000-000000000001');
        $trigger = $this->makeAgentTrigger($human, self::MESSAGE_UUID);

        // (a1) route = 'outbox' -> capture is no-op, outbox is allowed.
        $guard->assign(self::BOT_ID, self::CHANNEL_ID, AgentRouteGuard::ROUTE_OUTBOX);
        self::assertTrue($guard->allowsOutbox(self::BOT_ID, self::CHANNEL_ID));
        self::assertFalse($guard->allowsCapture(self::BOT_ID, self::CHANNEL_ID));
        self::assertFalse($guard->shouldTrigger($trigger));
        self::assertNull($guard->captureTriggerKey($trigger));
        self::assertSame(
            self::MESSAGE_UUID,
            $guard->evaluateTrigger(
                self::BOT_ID,
                self::CHANNEL_ID,
                AgentRouteGuard::ROUTE_OUTBOX,
                'message.created',
                self::MESSAGE_UUID,
                $human,
                ActorKind::Human,
            ),
        );

        // (a2) route = 'capture' -> outbox is no-op, capture is allowed.
        $guard->assign(self::BOT_ID, self::CHANNEL_ID, AgentRouteGuard::ROUTE_CAPTURE);
        self::assertFalse($guard->allowsOutbox(self::BOT_ID, self::CHANNEL_ID));
        self::assertTrue($guard->allowsCapture(self::BOT_ID, self::CHANNEL_ID));
        self::assertTrue($guard->shouldTrigger($trigger));
        self::assertSame(self::MESSAGE_UUID, $guard->captureTriggerKey($trigger));
        self::assertNull(
            $guard->evaluateTrigger(
                self::BOT_ID,
                self::CHANNEL_ID,
                AgentRouteGuard::ROUTE_OUTBOX,
                'message.created',
                self::MESSAGE_UUID,
                $human,
                ActorKind::Human,
            ),
        );
    }

    public function testConcurrentOutboxAndCapturePathsProduceSingleTurnViaMessageUuidTriggerKey(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        AgentRoutesSchema::installOnPdo($pdo);
        $pdo->exec(<<<'SQL'
CREATE TABLE agt_turns (
    turn_id INTEGER PRIMARY KEY AUTOINCREMENT,
    bot_id TEXT NOT NULL,
    conversation_key TEXT NOT NULL,
    trigger_key TEXT NOT NULL,
    UNIQUE (bot_id, conversation_key, trigger_key)
);
SQL);

        $guard = AgentRouteGuard::fromPdo($pdo);
        $human = ActorRef::of(ActorRef::USER, '00000000-0000-4000-8000-000000000001');
        $snapshot = $this->makeMessageSnapshot(self::MESSAGE_UUID, $human);

        // Rolling deploy race: first route is outbox (with outbox_event_id = 'evt-outbox-999'),
        // then route flips to capture on another node. Both MUST derive trigger_key = chatom_message_uuid!
        $guard->assign(self::BOT_ID, self::CHANNEL_ID, AgentRouteGuard::ROUTE_OUTBOX);
        $outboxTriggerKey = IncomingConsumer::triggerKey($snapshot);
        self::assertSame(self::MESSAGE_UUID, $outboxTriggerKey);
        self::assertNotSame('evt-outbox-999', $outboxTriggerKey);

        $guard->assign(self::BOT_ID, self::CHANNEL_ID, AgentRouteGuard::ROUTE_CAPTURE);
        $captureTriggerKey = $guard->captureTriggerKey($this->makeAgentTrigger($human, self::MESSAGE_UUID));
        self::assertSame(self::MESSAGE_UUID, $captureTriggerKey);
        self::assertSame($outboxTriggerKey, $captureTriggerKey);

        // Insert both into agt_turns with UNIQUE(bot_id, conversation_key, trigger_key) -> exactly 1 turn!
        $insert = $pdo->prepare(
            'INSERT OR IGNORE INTO agt_turns (bot_id, conversation_key, trigger_key) VALUES (:bot, :conv, :trig)',
        );
        $insert->execute([':bot' => self::BOT_ID, ':conv' => self::CHANNEL_ID, ':trig' => $outboxTriggerKey]);
        $insert->execute([':bot' => self::BOT_ID, ':conv' => self::CHANNEL_ID, ':trig' => $captureTriggerKey]);

        $count = (int) $pdo->query('SELECT COUNT(*) FROM agt_turns')->fetchColumn();
        self::assertSame(1, $count);
    }

    public function testBotReplyDoesNotCreateLoopAndMaxBotHopsIsEnforced(): void
    {
        $guard = AgentRouteGuard::inMemory(maxBotHops: 0);
        $guard->assign(self::BOT_ID, self::CHANNEL_ID, AgentRouteGuard::ROUTE_CAPTURE);

        $ownBot = ActorRef::of(AssistantProvider::TYPE, self::BOT_ID);
        $otherBot = ActorRef::of('bot', '00000000-0000-4000-8000-000000000099');
        $human = ActorRef::of(ActorRef::USER, '00000000-0000-4000-8000-000000000001');

        // Own bot reply must never re-trigger.
        self::assertFalse($guard->shouldTrigger($this->makeAgentTrigger($ownBot, self::MESSAGE_UUID, ActorKind::Agent)));
        // Another bot reply must never trigger.
        self::assertFalse($guard->shouldTrigger($this->makeAgentTrigger($otherBot, self::MESSAGE_UUID, ActorKind::Agent)));
        // Non-zero bot hops when maxBotHops=0 must not trigger.
        self::assertFalse($guard->shouldTrigger($this->makeAgentTrigger($human, self::MESSAGE_UUID, ActorKind::Human, depth: 1)));

        // Outbox route enforces the exact same bot suppression.
        $guard->assign(self::BOT_ID, self::CHANNEL_ID, AgentRouteGuard::ROUTE_OUTBOX);
        self::assertNull($guard->evaluateTrigger(self::BOT_ID, self::CHANNEL_ID, AgentRouteGuard::ROUTE_OUTBOX, 'message.created', self::MESSAGE_UUID, $ownBot, ActorKind::Agent));
        self::assertNull($guard->evaluateTrigger(self::BOT_ID, self::CHANNEL_ID, AgentRouteGuard::ROUTE_OUTBOX, 'message.created', self::MESSAGE_UUID, $otherBot, ActorKind::Agent));
        self::assertNull($guard->evaluateTrigger(self::BOT_ID, self::CHANNEL_ID, AgentRouteGuard::ROUTE_OUTBOX, 'message.created', self::MESSAGE_UUID, $human, ActorKind::Human, botHops: 1));
    }

    public function testMessageEditDoesNotTriggerTurnWithoutExplicitRegenerateCommand(): void
    {
        $guard = AgentRouteGuard::inMemory();
        $human = ActorRef::of(ActorRef::USER, '00000000-0000-4000-8000-000000000001');

        // Capture route ignores edited messages.
        $guard->assign(self::BOT_ID, self::CHANNEL_ID, AgentRouteGuard::ROUTE_CAPTURE);
        $editedTrigger = $this->makeAgentTrigger($human, self::MESSAGE_UUID, editedAt: new DateTimeImmutable('2026-12-14T12:05:00+00:00'));
        self::assertFalse($guard->shouldTrigger($editedTrigger));
        self::assertNull($guard->captureTriggerKey($editedTrigger));

        // Explicit regeneration command with its own trigger_key is accepted.
        self::assertSame(
            'regen-cmd-001',
            $guard->captureTriggerKey($editedTrigger, explicitRegenerate: true, regenerateTriggerKey: 'regen-cmd-001'),
        );

        // Outbox route ignores message.edit and message.updated.
        $guard->assign(self::BOT_ID, self::CHANNEL_ID, AgentRouteGuard::ROUTE_OUTBOX);
        self::assertNull($guard->evaluateTrigger(self::BOT_ID, self::CHANNEL_ID, AgentRouteGuard::ROUTE_OUTBOX, 'message.edit', self::MESSAGE_UUID, $human));
        self::assertNull($guard->evaluateTrigger(self::BOT_ID, self::CHANNEL_ID, AgentRouteGuard::ROUTE_OUTBOX, 'message.updated', self::MESSAGE_UUID, $human));
    }

    public function testAgentRoutesSchemaSqlCheckAndTranscriptPluginRegistration(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        AgentRoutesSchema::installOnPdo($pdo);

        // SQL CHECK constraint must reject invalid route values directly at DB level.
        $this->expectException(PDOException::class);
        $pdo->exec("INSERT INTO agent_routes (bot_id, channel_id, route) VALUES ('b1', 'c1', 'invalid_route')");
    }

    public function testTranscriptPluginRegistersAgentRoutesSchemaAndGuardStage(): void
    {
        $plugin = new TranscriptPlugin;
        $registrar = new PluginRegistrar('agentools.chatom');
        $plugin->contribute($registrar);
        $declarations = $registrar->declarations();

        $schemaIds = array_map(
            static fn (mixed $def): string => is_object($def) ? $def->id : (string) $def,
            $declarations['schema'] ?? [],
        );
        self::assertContains(TranscriptPlugin::ROUTES_SCHEMA_ID, $schemaIds);

        $stageIds = array_map(
            static fn (mixed $stage): string => $stage->id,
            $declarations['stages'] ?? [],
        );
        self::assertContains(TranscriptPlugin::ROUTE_GUARD_STAGE, $stageIds);
    }

    public function testIncomingConsumerResolveTriggersHonorsRouteGuardAndMessageUuid(): void
    {
        $human = ActorRef::of(ActorRef::USER, '00000000-0000-4000-8000-000000000001');
        $snapshot = $this->makeMessageSnapshot(self::MESSAGE_UUID, $human);

        $guard = AgentRouteGuard::inMemory();
        $consumer = $this->makeIncomingConsumer($snapshot, $guard);
        $space = $this->makeSpaceStub('default');
        $record = new OutboxRecord(
            eventId: 'evt-outbox-distinct-id',
            event: 'message.created',
            payload: [
                'id' => self::MESSAGE_UUID,
                'channel_id' => self::CHANNEL_ID,
                '__resource_revision' => 1,
            ],
            topic: self::CHANNEL_ID,
        );

        // When unassigned on a configured guard, IncomingConsumer fails closed (no-op).
        self::assertTrue($guard->isConfigured());
        self::assertSame([], $consumer->resolveTriggers($space, $record));

        // When route is 'capture', IncomingConsumer must be a no-op.
        $guard->assign(self::BOT_ID, self::CHANNEL_ID, AgentRouteGuard::ROUTE_CAPTURE);
        self::assertSame([], $consumer->resolveTriggers($space, $record));

        // When route is 'outbox', IncomingConsumer resolves trigger_key = chatom_message_uuid (never eventId).
        $guard->assign(self::BOT_ID, self::CHANNEL_ID, AgentRouteGuard::ROUTE_OUTBOX);
        $triggers = $consumer->resolveTriggers($space, $record);
        self::assertCount(1, $triggers);
        self::assertSame(self::MESSAGE_UUID, $triggers[0]['trigger_key']);
        self::assertNotSame($record->eventId, $triggers[0]['trigger_key']);
        self::assertSame(AgentRouteGuard::ROUTE_OUTBOX, $triggers[0]['route']);

        // message.edit must return empty triggers.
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
        self::assertSame([], $consumer->resolveTriggers($space, $editRecord));
    }

    public function testTextResponsePublisherIdempotencyNodesAndConflict(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $space = SpaceId::from('default');
        $channel = ChannelId::from(self::CHANNEL_ID);
        $human = ActorRef::of(ActorRef::USER, '00000000-0000-4000-8000-000000000001');
        $triggerSnapshot = $this->makeMessageSnapshot(self::MESSAGE_UUID, $human);

        $sentCommands = [];
        $messages = new class($sentCommands) implements Messages
        {
            /** @var array<string, array{hash: string, view: MessageView}> */
            private array $byClientId = [];

            private int $seq = 10;

            /** @param list<SendMessage> $sentCommands */
            public function __construct(private array &$sentCommands) {}

            public function send(SendMessage $command): SendMessageResult
            {
                $this->sentCommands[] = $command;
                $clientId = $command->clientMessageId ?? '';
                $hash = hash('sha256', json_encode($command->content->toArray(), JSON_THROW_ON_ERROR));

                if ($clientId !== '' && isset($this->byClientId[$clientId])) {
                    if ($this->byClientId[$clientId]['hash'] !== $hash) {
                        throw new ReceiptConflictException('duplicate client_message_id with different body');
                    }

                    return new SendMessageResult($this->byClientId[$clientId]['view'], ReceiptCode::Replayed);
                }

                $now = new DateTimeImmutable('2026-12-14T12:00:00+00:00');
                $id = sprintf('00000000-0000-4000-8000-%012d', ++$this->seq);
                $view = new MessageView(
                    id: MessageId::from($id),
                    channel: $command->channel,
                    sender: $command->sender,
                    type: MessageType::Regular,
                    status: MessageStatus::Sent,
                    content: $command->content,
                    body: 'published',
                    silent: false,
                    replyTo: $command->replyTo,
                    parent: null,
                    reactions: [],
                    clientMessageId: $command->clientMessageId,
                    position: $this->seq,
                    revision: 1,
                    extraData: null,
                    nodes: [],
                    contributions: [],
                    extra: [],
                    editedAt: null,
                    createdAt: $now,
                    updatedAt: $now,
                );

                if ($clientId !== '') {
                    $this->byClientId[$clientId] = ['hash' => $hash, 'view' => $view];
                }

                return new SendMessageResult($view, ReceiptCode::Created);
            }

            public function edit(EditMessage $command): MessageView
            {
                throw new \LogicException('not used');
            }

            public function delete(DeleteMessage $command): void {}

            public function purge(PurgeMessage $command): void {}

            public function find(FindMessage $query): MessageView
            {
                throw new \LogicException('not used');
            }

            public function findMany(FindMessages $query): array
            {
                return [];
            }

            public function history(MessageHistory $query): Page
            {
                return new Page([]);
            }
        };

        $outgoing = new OutgoingDelivery(
            messages: $messages,
            owner: new class implements OwnerDeliveryGate
            {
                public function assertCurrent(DeliveryIntent $intent, string $fence): void {}
            },
            access: $this->makePermissiveBridgeAccess($triggerSnapshot, $pdo),
            receiptStore: $pdo,
        );

        $publisher = new TextResponsePublisher($outgoing);

        $source = SourceReference::fromArray(['owner' => 'chatom', 'id' => self::MESSAGE_UUID, 'channel_id' => self::CHANNEL_ID]);
        $input = new IncomingInput(
            tenant: null,
            origin: $space,
            space: $space,
            eventId: 'evt-1',
            family: 'message.created',
            source: $source,
            revision: 1,
            target: new IncomingTarget(self::BOT_ID, 'policy-v1'),
        );
        $response = ResponseIdentity::fromArray([
            'assistant_ref' => self::BOT_ID,
            'session_ref' => 'sess-1',
            'turn_ref' => 'turn-1',
            'response_version' => 1,
            'state' => 'final',
            'supersedes' => null,
        ]);

        $deliveryId = 'dlv-00000000-0000-4000-8000-000000000777';
        $first = $publisher->publishText(
            deliveryId: $deliveryId,
            tenant: null,
            space: $space,
            destination: $channel,
            responseRef: 'resp-1',
            response: $response,
            body: 'Answer with citations',
            input: $input,
            policyRevision: 'policy-v1',
            fence: 'fence-1',
            citations: [['source' => $source, 'revision' => 1]],
            artifacts: [['source' => SourceReference::fromArray(['owner' => 'artifacts', 'id' => 'art-1'])]],
            actions: [['source' => SourceReference::fromArray(['owner' => 'actions', 'id' => 'act-1'])]],
        );

        self::assertSame($deliveryId, $first['delivery_id']);
        self::assertSame(ReceiptCode::Created, $first['receipt']);
        self::assertCount(1, $sentCommands);
        self::assertSame($deliveryId, $sentCommands[0]->clientMessageId);

        $extSlugs = array_map(
            static fn (array $attrs): string => (string) ($attrs['ext'] ?? ''),
            $sentCommands[0]->content->extensionNodes(),
        );
        self::assertSame(
            ['agentools.response', 'agentools.ai-citation', 'agentools.artifact-ref', 'agentools.action-ref'],
            $extSlugs,
        );

        // Replay with same delivery_id and identical payload returns same message_id and revision without creating a duplicate!
        $replay = $publisher->publishText(
            deliveryId: $deliveryId,
            tenant: null,
            space: $space,
            destination: $channel,
            responseRef: 'resp-1',
            response: $response,
            body: 'Answer with citations',
            input: $input,
            policyRevision: 'policy-v1',
            fence: 'fence-1',
            citations: [['source' => $source, 'revision' => 1]],
            artifacts: [['source' => SourceReference::fromArray(['owner' => 'artifacts', 'id' => 'art-1'])]],
            actions: [['source' => SourceReference::fromArray(['owner' => 'actions', 'id' => 'act-1'])]],
        );

        self::assertSame($first['message_id'], $replay['message_id']);
        self::assertSame($first['revision'], $replay['revision']);
        self::assertSame(ReceiptCode::Replayed, $replay['receipt']);
        self::assertCount(1, $sentCommands);

        // Replay with same delivery_id and DIFFERENT body must throw conflict!
        $this->expectException(BridgeFailure::class);
        $this->expectExceptionMessage('DELIVERY_PAYLOAD_CONFLICT');
        $publisher->publishText(
            deliveryId: $deliveryId,
            tenant: null,
            space: $space,
            destination: $channel,
            responseRef: 'resp-1',
            response: $response,
            body: 'Mutated conflicting body',
            input: $input,
            policyRevision: 'policy-v1',
            fence: 'fence-1',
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
            content: MessageDocument::fromPlainText('hello'),
            body: 'hello',
            silent: false,
            replyTo: null,
            parent: null,
            reactions: [],
            clientMessageId: null,
            position: 1,
            revision: $editedAt === null ? 1 : 2,
            extraData: null,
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

    private function makeMessageSnapshot(string $uuid, ActorRef $sender): MessageSnapshot
    {
        $now = new DateTimeImmutable('2026-12-14T12:00:00+00:00');

        return new MessageSnapshot(
            id: MessageId::from($uuid),
            channel: ChannelId::from(self::CHANNEL_ID),
            sender: $sender,
            type: MessageType::Regular,
            status: MessageStatus::Sent,
            content: MessageDocument::fromPlainText('hello'),
            body: 'hello',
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

    private function makeIncomingConsumer(MessageSnapshot $snapshot, AgentRouteGuard $guard): IncomingConsumer
    {
        $selection = new class implements IncomingSelection
        {
            public function targets(SpaceId $origin, MessageSnapshot $message): array
            {
                return [new IncomingTarget('00000000-0000-4000-8000-000000000010', 'policy-v1')];
            }
        };

        $messages = new class($snapshot) implements MessageSnapshotReader
        {
            public function __construct(private MessageSnapshot $snapshot) {}

            public function find(SpaceId $space, MessageId $id): ?MessageSnapshot
            {
                return $id->value === $this->snapshot->id->value ? $this->snapshot : null;
            }

            public function findMany(SpaceId $space, array $ids): array
            {
                return [$this->snapshot];
            }
        };

        $deliveries = (new ReflectionClass(DeliveryWriter::class))->newInstanceWithoutConstructor();
        $scope = $this->makeBridgeScope();
        $lifecycle = (new ReflectionClass(SourceLifecycle::class))->newInstanceWithoutConstructor();

        return new IncomingConsumer($selection, $messages, $deliveries, $scope, $lifecycle, $guard, 0);
    }

    private function makeSpaceDefinitions(): SpaceDefinitions
    {
        return new class implements SpaceDefinitions
        {
            public function get(SpaceId $space): Space
            {
                $reflection = new ReflectionClass(Space::class);
                /** @var Space $instance */
                $instance = $reflection->newInstanceWithoutConstructor();
                $reflection->getProperty('id')->setValue($instance, $space->value);
                if ($reflection->hasProperty('tableMap')) {
                    $reflection->getProperty('tableMap')->setValue($instance, [
                        'agentools_sources' => 'agentools_sources',
                        'agentools_cleanup_receipts' => 'agentools_cleanup_receipts',
                    ]);
                }
                if ($reflection->hasProperty('tablePrefix')) {
                    $reflection->getProperty('tablePrefix')->setValue($instance, null);
                }
                if ($reflection->hasProperty('aliasOf')) {
                    $reflection->getProperty('aliasOf')->setValue($instance, null);
                }

                return $instance;
            }

            public function all(): array
            {
                return [];
            }

            public function has(SpaceId $space): bool
            {
                return true;
            }

            public function default(): Space
            {
                return $this->get(SpaceId::from('default'));
            }
        };
    }

    private function makeBridgeScope(?SpaceDefinitions $spaces = null): BridgeScope
    {
        $spaces ??= $this->makeSpaceDefinitions();

        $tenants = new class implements TenantContext
        {
            public function current(): ?TenantKey
            {
                return null;
            }
        };

        return new BridgeScope($spaces, $tenants);
    }

    private function makeSpaceStub(string $id): Space
    {
        return $this->makeSpaceDefinitions()->get(SpaceId::from($id));
    }

    private function makePermissiveBridgeAccess(MessageSnapshot $snapshot, PDO $pdo): BridgeAccess
    {
        $channelAccess = new class implements ChannelAccess
        {
            public function view(SpaceId $space, ChannelId $channel, ActorRef $actor): bool
            {
                return true;
            }

            public function decide(SpaceId $space, ChannelId $channel, ActorRef $actor, GrantableAction $action): AccessDecision
            {
                throw new LogicException('not used');
            }

            public function lock(OperationContext $context, ChannelId $channel): LockedChannel
            {
                throw new LogicException('not used');
            }

            public function reauthorize(OperationContext $context, LockedChannel $channel, ?GrantableAction $action, ChannelAccessIntent $intent = ChannelAccessIntent::Read): AuthorizedChannel
            {
                throw new LogicException('not used');
            }
        };

        $viewerMessages = new class implements ViewerMessageReader
        {
            public function history(ViewerMessageHistory $query): Page
            {
                return new Page([]);
            }

            public function visibilityOf(SpaceId $space, ActorRef $viewer, array $references): array
            {
                $out = [];
                foreach ($references as $ref) {
                    $out[$ref->message->value] = MessageReadVisibility::Visible;
                }

                return $out;
            }
        };

        $owners = new class implements OwnerVisibility
        {
            public function visible(SpaceId $space, ActorRef $viewer, array $sources): array
            {
                $out = [];
                foreach ($sources as $s) {
                    $out[$s->key()] = true;
                }

                return $out;
            }
        };

        $snapshots = new class($snapshot) implements MessageSnapshotReader
        {
            public function __construct(private MessageSnapshot $snapshot) {}

            public function find(SpaceId $space, MessageId $id): ?MessageSnapshot
            {
                return $id->value === $this->snapshot->id->value ? $this->snapshot : null;
            }

            public function findMany(SpaceId $space, array $ids): array
            {
                return [$this->snapshot];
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

        $pdo->exec('CREATE TABLE IF NOT EXISTS agentools_sources (source_key TEXT PRIMARY KEY, watermark INTEGER NOT NULL, admitted INTEGER NOT NULL, closed INTEGER NOT NULL, purged INTEGER NOT NULL)');

        $connection = new SQLiteConnection($pdo);
        $spaces = $this->makeSpaceDefinitions();
        $scope = $this->makeBridgeScope($spaces);
        $transactions = new class($connection) implements SpaceTransactions
        {
            public function __construct(private Connection $connection) {}

            public function run(SpaceId $space, Closure $work): mixed
            {
                return $work();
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

        $deliveries = (new ReflectionClass(DeliveryWriter::class))->newInstanceWithoutConstructor();
        $outbox = (new ReflectionClass(OutboxWriter::class))->newInstanceWithoutConstructor();
        $lifecycle = new SourceLifecycle($transactions, $spaces, $scope, $deliveries, $outbox);

        $source = SourceReference::fromArray(['owner' => 'chatom', 'id' => $snapshot->id->value, 'channel_id' => $snapshot->channel->value]);
        $sourceKey = $lifecycle->sourceKey(null, SpaceId::from('default'), $source);
        $stmt = $pdo->prepare('INSERT OR REPLACE INTO agentools_sources (source_key, watermark, admitted, closed, purged) VALUES (:k, 1, 1, 0, 0)');
        $stmt->execute([':k' => $sourceKey]);

        return new BridgeAccess(
            access: new SourceAccess($channelAccess, $viewerMessages, $owners),
            messages: $snapshots,
            assistants: $assistants,
            scope: $scope,
            lifecycle: $lifecycle,
        );
    }
}
