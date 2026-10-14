<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Channels\Data\ChannelTypeDefinition;
use Chatom\Channels\Models\Channel;
use Chatom\ChatManager;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Models\Message;
use Chatom\ReadState\Internal\Services\ReadReceiptService;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Testkit\DriverTesting;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * Proves slice p3s5a: a real read-cursor advance ADDITIONALLY fans a viewer-scoped
 * `viewer.read` out via BroadcastDriver::toUser(readerId), alongside the unchanged
 * channel `message.read` fan-out — so the reader's OTHER sessions (including ones
 * not subscribed to that channel, e.g. a channel-list / global unread badge)
 * reconcile read state without a refetch.
 *
 * The spy driver here records BOTH toChannel() AND toUser() calls (the sibling
 * channel-only broadcast spy does not record toUser), so this file can pin the
 * viewer leg: its event name, the target userId (readerId) and the exact payload
 * { channel_id, reader_id, last_read_message_id, unread_count }. The fan-out is
 * driven through the REAL ReadReceiptService::markRead, which dispatches
 * MessagesRead after-commit only on a transition — so the same advance-only gate
 * that governs `message.read` governs `viewer.read`.
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    // Route the default space's broadcast fan-out into the spy registered below.
    ChatomConfig::set('chatom.drivers.broadcast', 'spy');
});

// ---------------------------------------------------------------------------
// Fixtures
// ---------------------------------------------------------------------------

function vrActor(string|int $id, string $name = 'Actor'): Actor
{
    return new class($id, $name) implements Actor
    {
        public function __construct(
            private readonly string|int $id,
            private readonly string $name,
        ) {}

        public function getChatomId(): string|int
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return $this->name;
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

function vrChannel(string $type = 'messaging', array $memberIds = []): Channel
{
    $channel = Channel::query()->create([
        'type' => $type,
        'created_by_type' => 'user', 'created_by_id' => 'ee243325-9b0f-e399-b40e-81d2c98a38b6',
    ]);

    foreach ($memberIds as $userId) {
        ChannelMember::query()->create([
            'channel_id' => $channel->getKey(),
            'actor_type' => 'user', 'actor_id' => $userId,
            'channel_role' => MemberRole::Member,
            'joined_at' => now(),
            'notifications' => true,
        ]);
    }

    return $channel;
}

function vrMessage(Channel $channel, string|int $senderId, array $attributes = []): Message
{
    return Message::query()->create(array_merge([
        'channel_id' => $channel->getKey(),
        'sender_type' => 'user',
        'sender_id' => $senderId,
        'type' => MessageType::Regular,
        'body' => 'body',
        'status' => MessageStatus::Sent,
        'silent' => false,
    ], $attributes));
}

/**
 * A spy BroadcastDriver registered as 'spy' that records BOTH channel (toChannel)
 * and viewer (toUser) fan-outs, so the viewer leg is observable end-to-end.
 */
function registerViewerSpy(): stdClass
{
    $spy = new stdClass;
    $spy->channelCalls = [];
    $spy->userCalls = [];

    /** @var ChatManager $manager */
    $manager = app(ChatManager::class);

    DriverTesting::register(app(), 'broadcast', 'spy', static function () use ($spy): BroadcastDriver {
        return new class($spy) implements BroadcastDriver
        {
            public function __construct(private readonly stdClass $spy) {}

            public function toChannel(SpaceId $space, string $channelId, string $event, array $payload): void
            {
                $this->spy->channelCalls[] = [
                    'channelId' => $channelId,
                    'event' => $event,
                    'payload' => $payload,
                ];
            }

            public function toUser(ActorRef $actor, string $event, array $payload): void
            {
                $this->spy->userCalls[] = [
                    'userId' => (string) $actor,
                    'event' => $event,
                    'payload' => $payload,
                ];
            }

            public function toPresence(SpaceId $space, string $channelId, string $event, array $payload): void {}
        };
    });

    return $spy;
}

/**
 * @return array<int, array{userId: string|int, event: string, payload: array<string, mixed>}>
 */
function vrUserCallsFor(stdClass $spy, string $event): array
{
    return array_values(array_filter(
        $spy->userCalls,
        static fn (array $call): bool => $call['event'] === 'chatom.'.$event,
    ));
}

/**
 * @return array<int, array{channelId: string, event: string, payload: array<string, mixed>}>
 */
function vrChannelCallsFor(stdClass $spy, string $event): array
{
    return array_values(array_filter(
        $spy->channelCalls,
        static fn (array $call): bool => $call['event'] === 'chatom.'.$event,
    ));
}

function vrReadReceiptService(): ReadReceiptService
{
    return app(ReadReceiptService::class);
}

// ===========================================================================
// AC1: advance fans BOTH channel message.read AND viewer-scoped viewer.read
// ===========================================================================

it('fans BOTH message.read and viewer.read on a real cursor advance', function (): void {
    $spy = registerViewerSpy();

    $channel = vrChannel(memberIds: ['1de9b0a3-0075-ae8c-303e-b420c103c320']);
    $target = vrMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', ['body' => 'seen']);

    vrReadReceiptService()->markRead($channel, vrActor('1de9b0a3-0075-ae8c-303e-b420c103c320'), $target);

    // The channel leg (shared) is unchanged.
    expect(vrChannelCallsFor($spy, 'message.read'))->toHaveCount(1);

    // The viewer leg is scoped to the reader via toUser.
    $viewer = vrUserCallsFor($spy, 'viewer.read');

    expect($viewer)->toHaveCount(1)
        ->and($viewer[0]['userId'])->toBe('user:1de9b0a3-0075-ae8c-303e-b420c103c320')
        ->and($viewer[0]['payload']['data']['channel_id'])->toBe((string) $channel->getKey())
        ->and($viewer[0]['payload']['data']['reader']['id'])->toBe('1de9b0a3-0075-ae8c-303e-b420c103c320')
        ->and($viewer[0]['payload']['data']['last_read_message_id'])->toBe((string) $target->getKey())
        ->and($viewer[0]['payload']['data'])->toHaveKey('unread_count');
});

// ===========================================================================
// AC2: fires ONLY on a real cursor advance — re-mark emits neither event
// ===========================================================================

it('does NOT fan viewer.read again on a no-op re-mark of the held position', function (): void {
    $spy = registerViewerSpy();

    $channel = vrChannel(memberIds: ['1de9b0a3-0075-ae8c-303e-b420c103c320']);
    $target = vrMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', ['body' => 'seen']);

    // First mark = real advance; second mark holds the same cursor = no transition.
    vrReadReceiptService()->markRead($channel, vrActor('1de9b0a3-0075-ae8c-303e-b420c103c320'), $target);
    vrReadReceiptService()->markRead($channel, vrActor('1de9b0a3-0075-ae8c-303e-b420c103c320'), $target);

    expect(vrUserCallsFor($spy, 'viewer.read'))->toHaveCount(1)
        ->and(vrChannelCallsFor($spy, 'message.read'))->toHaveCount(1);
});

it('fans NEITHER event when re-marking a pre-seeded held position (no transition)', function (): void {
    $spy = registerViewerSpy();

    $channel = vrChannel(memberIds: ['1de9b0a3-0075-ae8c-303e-b420c103c320']);
    $target = vrMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', ['body' => 'already read']);

    ChannelMember::query()
        ->where('channel_id', $channel->getKey())
        ->where('actor_id', '1de9b0a3-0075-ae8c-303e-b420c103c320')
        ->update([
            'last_read_message_id' => $target->getKey(),
            'last_read_position' => (int) $target->position,
        ]);

    vrReadReceiptService()->markRead($channel, vrActor('1de9b0a3-0075-ae8c-303e-b420c103c320'), $target);

    expect(vrUserCallsFor($spy, 'viewer.read'))->toBe([])
        ->and(vrChannelCallsFor($spy, 'message.read'))->toBe([]);
});

// ===========================================================================
// AC3: gated by the channel type's readEvents flag exactly like message.read
// ===========================================================================

it('fans NEITHER message.read NOR viewer.read when the type has readEvents off', function (): void {
    $spy = registerViewerSpy();

    $registry = channelTypesFixture(config('chatom.channel_types', []));
    $registry = channelTypeRegistryFixture($registry, 'silent-reads', (new ChannelTypeDefinition)->with(readEvents: false));
    app()->instance(ChannelTypeRegistry::class, $registry);

    $channel = vrChannel(type: 'silent-reads', memberIds: ['1de9b0a3-0075-ae8c-303e-b420c103c320']);
    $target = vrMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', ['body' => 'seen but quiet']);

    vrReadReceiptService()->markRead($channel, vrActor('1de9b0a3-0075-ae8c-303e-b420c103c320'), $target);

    expect(vrUserCallsFor($spy, 'viewer.read'))->toBe([])
        ->and(vrChannelCallsFor($spy, 'message.read'))->toBe([]);
});

// ===========================================================================
// AC4: unread_count equals ReadReceiptService::unreadCount(channel, reader)
// ===========================================================================

it('carries unread_count == ReadReceiptService::unreadCount for a partial read', function (): void {
    $spy = registerViewerSpy();

    $channel = vrChannel(memberIds: ['1de9b0a3-0075-ae8c-303e-b420c103c320']);

    // Read up to an earlier message, leaving two later non-silent messages from
    // OTHER senders unread — so the counter is non-trivial (> 0).
    $seen = vrMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', [
        'body' => 'seen',
        'created_at' => now()->subMinutes(3),
    ]);
    vrMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', [
        'body' => 'unread 1',
        'created_at' => now()->subMinutes(2),
    ]);
    vrMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', [
        'body' => 'unread 2',
        'created_at' => now()->subMinute(),
    ]);

    vrReadReceiptService()->markRead($channel, vrActor('1de9b0a3-0075-ae8c-303e-b420c103c320'), $seen);

    $expected = vrReadReceiptService()->unreadCount($channel, vrActor('1de9b0a3-0075-ae8c-303e-b420c103c320'));

    $viewer = vrUserCallsFor($spy, 'viewer.read');

    expect($expected)->toBe(2)
        ->and($viewer)->toHaveCount(1)
        ->and($viewer[0]['payload']['data']['unread_count'])->toBe($expected)
        ->and($viewer[0]['payload']['data']['last_read_message_id'])->toBe((string) $seen->getKey());
});

it('carries unread_count 0 when the read reaches the latest message', function (): void {
    $spy = registerViewerSpy();

    $channel = vrChannel(memberIds: ['1de9b0a3-0075-ae8c-303e-b420c103c320']);
    $latest = vrMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', ['body' => 'seen all']);

    vrReadReceiptService()->markRead($channel, vrActor('1de9b0a3-0075-ae8c-303e-b420c103c320'), $latest);

    $viewer = vrUserCallsFor($spy, 'viewer.read');

    expect($viewer)->toHaveCount(1)
        ->and($viewer[0]['payload']['data']['unread_count'])->toBe(0)
        ->and($viewer[0]['payload']['data']['unread_count'])
        ->toBe(vrReadReceiptService()->unreadCount($channel, vrActor('1de9b0a3-0075-ae8c-303e-b420c103c320')));
});
