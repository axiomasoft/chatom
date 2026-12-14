<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Tests\Unit;

use AgenTools\Chatom\Bridge\ChannelEventCursor;
use AgenTools\Chatom\Contracts\VisibilityPolicy;
use AgenTools\Chatom\Schema\AgentRoutesSchema;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Data\MessageId;
use Chatom\Spaces\Data\SpaceId;
use Composer\Autoload\ClassLoader;
use InvalidArgumentException;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

foreach (ClassLoader::getRegisteredLoaders() as $loader) {
    $root = dirname(__DIR__, 4);
    $loader->addPsr4('AgenTools\\Chatom\\', $root.'/integrations/agentools-chatom/src/');
    $loader->addPsr4('AgenTools\\Chatom\\Tests\\', $root.'/integrations/agentools-chatom/tests/');
}

final class ChannelEventCursorTest extends TestCase
{
    public function testHiddenEventGapIsLegalAndHeartbeatAdvancesLastEventId(): void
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

    public function testTurnStatusAllowsOnlyServiceStatesAndSchemaRejectsUnknownEventKind(): void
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
        AgentRoutesSchema::installOnPdo($pdo);

        $cursor = ChannelEventCursor::fromPdo($pdo, $policy);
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

        // SQL CHECK constraint on channel_events rejects unknown kinds directly.
        $this->expectException(PDOException::class);
        $pdo->exec("INSERT INTO channel_events (channel_id, event_seq, kind, payload_ref) VALUES ('c1', 99, 'text.delta', 'leak')");
    }
}
