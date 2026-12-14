<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Tests\Unit;

use AgenTools\Chatom\Bridge\ChannelEventCursor;
use AgenTools\Chatom\Contracts\VisibilityPolicy;
use AgenTools\Chatom\Schema\AgentRoutesSchema;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Data\MessageId;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Schema\Internal\Services\LiveSchemaWriter;
use Chatom\Schema\Internal\Services\SpaceSchemaFactory;
use Chatom\Spaces\Data\SpaceId;
use Composer\Autoload\ClassLoader;
use Illuminate\Database\QueryException;
use Illuminate\Database\SQLiteConnection;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;

foreach (ClassLoader::getRegisteredLoaders() as $loader) {
    $root = dirname(__DIR__, 4);
    $loader->addPsr4('AgenTools\\Chatom\\', $root.'/integrations/agentools-chatom/src/', prepend: true);
    $loader->addPsr4('AgenTools\\Chatom\\Tests\\', $root.'/integrations/agentools-chatom/tests/', prepend: true);
}

final class ChannelEventCursorTest extends TestCase
{
    public function test_hidden_event_gap_is_legal_and_heartbeat_advances_last_event_id(): void
    {
        $hiddenRefs = [
            'msg-11' => true,
            'msg-13' => true,
        ];

        $policy = new class($hiddenRefs) implements VisibilityPolicy
        {
            /** @param array<string, bool> $hiddenRefs */
            public function __construct(private array &$hiddenRefs) {}

            public function isMessageVisible(SpaceId $space, ChannelId $channel, ActorRef $viewer, MessageId $messageId): bool
            {
                return ! ($this->hiddenRefs[$messageId->value] ?? false);
            }

            public function isEventVisible(SpaceId $space, ChannelId $channel, ActorRef $viewer, string $kind, string $payloadRef): bool
            {
                return ! ($this->hiddenRefs[$payloadRef] ?? false);
            }
        };

        $cursor = ChannelEventCursor::inMemory($policy);
        $space = SpaceId::from('default');
        $channel = ChannelId::from('00000000-0000-4000-8000-000000000042');
        $viewer = ActorRef::of(ActorRef::USER, '00000000-0000-4000-8000-000000000001');

        // Append events: 10 (visible), 11 (hidden), 12 (visible).
        $cursor->append($channel->value, 10, ChannelEventCursor::KIND_MESSAGE_CREATED, 'msg-10');
        $cursor->append($channel->value, 11, ChannelEventCursor::KIND_MESSAGE_CREATED, 'msg-11');
        $cursor->append($channel->value, 12, ChannelEventCursor::KIND_MESSAGE_CREATED, 'msg-12');

        $batch1 = $cursor->poll($space, $channel, $viewer, lastEventId: null);
        self::assertFalse($batch1['requires_reload']);
        self::assertSame([10, 12], array_column($batch1['events'], 'event_seq'));
        self::assertSame(['message.created', 'message.created'], array_column($batch1['events'], 'event'));
        self::assertSame('12', $batch1['last_event_id']);

        // Append event 13 (hidden): polling after Last-Event-ID=12 emits a `cursor` heartbeat moving Last-Event-ID to 13!
        $cursor->append($channel->value, 13, ChannelEventCursor::KIND_MESSAGE_CREATED, 'msg-13');

        $batch2 = $cursor->poll($space, $channel, $viewer, lastEventId: $batch1['last_event_id']);
        self::assertFalse($batch2['requires_reload']);
        self::assertCount(1, $batch2['events']);
        self::assertSame(ChannelEventCursor::SSE_HEARTBEAT_EVENT, $batch2['events'][0]['event']);
        self::assertSame('13', $batch2['events'][0]['id']);
        self::assertSame(13, $batch2['events'][0]['event_seq']);
        self::assertSame('13', $batch2['last_event_id']);

        $sseFrame = ChannelEventCursor::formatSseFrame($batch2['events'][0]);
        self::assertStringContainsString("id: 13\n", $sseFrame);
        self::assertStringContainsString("event: cursor\n", $sseFrame);
        self::assertStringNotContainsString('msg-13', $sseFrame);

        // Subsequent visible event 14 streams cleanly from Last-Event-ID=13 with no reload and no offset drift.
        $cursor->append($channel->value, 14, ChannelEventCursor::KIND_MESSAGE_HIDDEN, 'msg-10');
        $batch3 = $cursor->poll($space, $channel, $viewer, lastEventId: $batch2['last_event_id']);
        self::assertFalse($batch3['requires_reload']);
        self::assertCount(1, $batch3['events']);
        self::assertSame(14, $batch3['events'][0]['event_seq']);
        self::assertSame(ChannelEventCursor::KIND_MESSAGE_HIDDEN, $batch3['events'][0]['event']);
        self::assertSame('14', $batch3['last_event_id']);
    }

    public function test_registered_sqlite_schema_enforces_channel_event_constraints_and_service_turn_status(): void
    {
        $policy = new class implements VisibilityPolicy
        {
            public function isMessageVisible(SpaceId $space, ChannelId $channel, ActorRef $viewer, MessageId $messageId): bool
            {
                return true;
            }

            public function isEventVisible(SpaceId $space, ChannelId $channel, ActorRef $viewer, string $kind, string $payloadRef): bool
            {
                return true;
            }
        };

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
            tablePrefix: 'sp1',
        );
        $spaceSchema = SpaceSchemaFactory::make(
            space: $schemaSpace,
            component: $step->id(),
            owned: $step->tables(),
            referenceable: $step->tables(),
            writer: new LiveSchemaWriter($connection),
            step: AgentRoutesSchema::STEP_ID,
        );

        // Install via the actual registered SpaceSchema + LiveSchemaWriter migration path!
        $step->up($spaceSchema);
        $physicalTable = $schemaSpace->table(AgentRoutesSchema::CHANNEL_EVENTS_TABLE);

        $cursor = ChannelEventCursor::fromPdo($pdo, $policy, $physicalTable);
        $channel = ChannelId::from('00000000-0000-4000-8000-000000000055');
        $cursor->appendTurnStatus($channel->value, 1, 'turn-1', 'queued');
        $cursor->appendTurnStatus($channel->value, 2, 'turn-1', 'thinking');
        $cursor->appendTurnStatus($channel->value, 3, 'turn-1', 'checking');
        $cursor->appendTurnStatus($channel->value, 4, 'turn-1', 'completed');

        $poll = $cursor->poll(
            SpaceId::from('default'),
            $channel,
            ActorRef::of(ActorRef::USER, 'u-1'),
            lastEventId: '0',
        );
        self::assertSame([1, 2, 3, 4], array_column($poll['events'], 'event_seq'));
        self::assertSame('4', $poll['last_event_id']);

        // Reject non-service turn.status (e.g. early text fragment).
        $thrown = false;
        try {
            $cursor->appendTurnStatus($channel->value, 5, 'turn-1', 'partial_text_delta');
        } catch (InvalidArgumentException) {
            $thrown = true;
        }
        self::assertTrue($thrown, 'Non-service turn.status must be rejected.');

        // Registered SQLite migration constraints must reject unknown event kinds on INSERT and UPDATE.
        $invalidKindRejected = false;
        try {
            $connection->table($physicalTable)->insert([
                'channel_id' => 'c1',
                'event_seq' => 99,
                'kind' => 'text.delta',
                'payload_ref' => 'leak',
            ]);
        } catch (QueryException) {
            $invalidKindRejected = true;
        }
        self::assertTrue($invalidKindRejected, 'Registered SQLite schema must reject invalid channel_events.kind on INSERT.');

        $invalidSeqRejected = false;
        try {
            $connection->table($physicalTable)->insert([
                'channel_id' => 'c1',
                'event_seq' => 0,
                'kind' => 'message.created',
                'payload_ref' => 'zero-seq',
            ]);
        } catch (QueryException) {
            $invalidSeqRejected = true;
        }
        self::assertTrue($invalidSeqRejected, 'Registered SQLite schema must reject non-positive event_seq.');

        $invalidUpdateRejected = false;
        try {
            $connection->table($physicalTable)
                ->where('channel_id', $channel->value)
                ->where('event_seq', 1)
                ->update(['kind' => 'text.delta']);
        } catch (QueryException) {
            $invalidUpdateRejected = true;
        }
        self::assertTrue($invalidUpdateRejected, 'Registered SQLite schema must reject invalid channel_events.kind on UPDATE.');

        // down() cleanly drops triggers and tables.
        $step->down($spaceSchema);
        self::assertFalse($connection->getSchemaBuilder()->hasTable($physicalTable));
    }
}
