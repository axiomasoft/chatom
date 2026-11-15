<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Channels\Data\ChannelTypeDefinition;
use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\Channels\Models\Channel;
use Chatom\ChatManager;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Enums\DeleteScope;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Internal\Data\EditMessageInput;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Reactions\Internal\Services\ReactionService;
use Chatom\Reactions\Models\Reaction;
use Chatom\ReadState\Events\MessagesRead;
use Chatom\ReadState\Internal\Services\ReadReceiptService;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Testkit\DriverTesting;
use Illuminate\Support\Facades\Event;

/**
 * Proves the realtime bridge: broadcasting stages fan each post-commit mutation out over the
 * space's BroadcastDriver. The driver is a spy registered on the singleton
 * ChatManager (the same pattern SpaceDriverOverrideTest / MessagePipelineAtomicityTest
 * use) and pointed at by chatom.drivers.broadcast='spy', so a default-space mutation
 * routes the after-commit fan-out into the spy with the documented event name and
 * payload.
 *
 * Mutations are triggered through the real services (MessageService, ReactionService,
 * ChannelService, ReadReceiptService); after-commit stages run at the transaction boundary
 * — exactly as the existing after-commit broadcast tests rely on. message.created is
 * NOT this subscriber's job (the BroadcastMessage pipe owns it); the last scenarios
 * pin that send() emits exactly one message.created and the subscriber never doubles it.
 */
pest()->group('committed-baseline');

beforeEach(function (): void {
    // Route the default space's broadcast fan-out into the spy registered below.
    ChatomConfig::set('chatom.drivers.broadcast', 'spy');
    registerBroadcastSpyRecorder();
});

// ---------------------------------------------------------------------------
// Fixtures — Actor stub, channel/member/message helpers, spy driver
// ---------------------------------------------------------------------------

function bdeActor(string|int $id, string $name = 'Actor'): Actor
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

function bdeChannel(string $type = 'messaging', array $memberIds = []): Channel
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

function bdeMessage(Channel $channel, string|int $senderId = '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', array $attributes = []): Message
{
    return Message::query()->create(array_merge([
        'channel_id' => $channel->getKey(),
        'position' => 1,
        'position_source' => 'backfill',
        'revision' => 1,
        'sender_type' => 'user',
        'sender_id' => $senderId,
        'type' => MessageType::Regular,
        'body' => 'original body',
        'status' => MessageStatus::Sent,
        'silent' => false,
    ], $attributes));
}

/**
 * A spy BroadcastDriver registered as 'spy' on the singleton ChatManager. The
 * holder records every toChannel() call with its full arguments so the test can
 * assert both the event name and the exact payload the subscriber fanned out.
 */
function registerBroadcastSpyRecorder(): stdClass
{
    $spy = new stdClass;
    $spy->channelCalls = [];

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

            public function toUser(ActorRef $actor, string $event, array $payload): void {}

            public function toPresence(SpaceId $space, string $channelId, string $event, array $payload): void {}
        };
    });

    return $spy;
}

/**
 * Every recorded call carrying the given broadcast event name.
 *
 * @return array<int, array{channelId: string, event: string, payload: array<string, mixed>}>
 */
function bdeCallsFor(stdClass $spy, string $event): array
{
    return array_values(array_filter(
        $spy->channelCalls,
        static fn (array $call): bool => $call['event'] === 'chatom.'.$event,
    ));
}

function bdeMessageService(): MessageService
{
    return app(MessageService::class);
}

function bdeReactionService(): ReactionService
{
    return app(ReactionService::class);
}

function bdeChannelService(): ChannelService
{
    return app(ChannelService::class);
}

function bdeReadReceiptService(): ReadReceiptService
{
    return app(ReadReceiptService::class);
}

// ===========================================================================
// 1. message.updated — edit fans out id / channel_id / body
// ===========================================================================

it('broadcasts message.updated with the right id, channel_id and body on edit', function (): void {
    $spy = registerBroadcastSpyRecorder();

    $channel = bdeChannel(memberIds: ['02bd92fa-a38a-aa6c-c0ea-75e59937a1ef']);
    $message = bdeMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', ['body' => 'before edit']);

    bdeMessageService()->edit($message, EditMessageInput::forMessage($message, body: 'after edit'), bdeActor((string) $message->sender_id));

    $calls = bdeCallsFor($spy, 'message.updated');

    expect($calls)->toHaveCount(1)
        ->and($calls[0]['channelId'])->toBe((string) $channel->getKey())
        ->and($calls[0]['payload']['data']['id'])->toBe((string) $message->getKey())
        ->and($calls[0]['payload']['data']['channel_id'])->toBe((string) $channel->getKey())
        ->and($calls[0]['payload']['data']['body'])->toBe('after edit')
        ->and($calls[0]['payload']['data']['edited_at'])->not->toBeNull();
});

// ===========================================================================
// 2. message.deleted — delete fans out id / channel_id / scope
// ===========================================================================

it('broadcasts message.deleted with id, channel_id and scope on delete', function (): void {
    $spy = registerBroadcastSpyRecorder();

    $channel = bdeChannel(memberIds: ['02bd92fa-a38a-aa6c-c0ea-75e59937a1ef']);
    $message = bdeMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef');

    bdeMessageService()->delete($message, bdeActor('02bd92fa-a38a-aa6c-c0ea-75e59937a1ef'), DeleteScope::Everyone, (int) $message->revision);

    $calls = bdeCallsFor($spy, 'message.deleted');

    expect($calls)->toHaveCount(1)
        ->and($calls[0]['channelId'])->toBe((string) $channel->getKey())
        ->and($calls[0]['payload']['data']['id'])->toBe((string) $message->getKey())
        ->and($calls[0]['payload']['data']['channel_id'])->toBe((string) $channel->getKey())
        ->and($calls[0]['payload']['data']['scope'])->toBe('everyone');
});

// ===========================================================================
// 3. reaction.added — message_id / channel_id / emoji / actor_id
// ===========================================================================

it('broadcasts reaction.added with message_id, channel_id, emoji and actor_id', function (): void {
    $spy = registerBroadcastSpyRecorder();

    $channel = bdeChannel(memberIds: ['14106c7e-2907-6a75-01b2-5177e2848fcc']);
    $message = bdeMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef');

    bdeReactionService()->add($message, bdeActor('14106c7e-2907-6a75-01b2-5177e2848fcc'), '👍');

    $calls = bdeCallsFor($spy, 'reaction.added');

    expect($calls)->toHaveCount(1)
        ->and($calls[0]['channelId'])->toBe((string) $channel->getKey())
        ->and($calls[0]['payload']['data']['message_id'])->toBe((string) $message->getKey())
        ->and($calls[0]['payload']['data']['channel_id'])->toBe((string) $channel->getKey())
        ->and($calls[0]['payload']['data']['emoji'])->toBe('👍')
        ->and($calls[0]['payload']['data']['reactor']['id'])->toBe('14106c7e-2907-6a75-01b2-5177e2848fcc')
        // The shared actor-tag rides every
        // The acting identity is typed in both data and envelope.
        ->and($calls[0]['payload']['chatomactor'])->toBe('user:14106c7e-2907-6a75-01b2-5177e2848fcc');
});

it('keeps distinct emoji of one reactor apart and removes only the named one', function (): void {
    registerBroadcastSpyRecorder();
    $actor = bdeActor('14106c7e-2907-6a75-01b2-5177e2848fcc');
    $channel = bdeChannel(memberIds: ['14106c7e-2907-6a75-01b2-5177e2848fcc']);
    $message = bdeMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef');

    // MySQL unicode collations weigh these alike; the stored identity must not.
    foreach (['👍', '😂', '🎉'] as $emoji) {
        bdeReactionService()->add($message, $actor, $emoji);
    }
    bdeReactionService()->remove($message, $actor, '😂');

    expect(Reaction::query()->where('message_id', $message->getKey())->pluck('emoji')->sort()->values()->all())
        ->toBe(collect(['👍', '🎉'])->sort()->values()->all());
});

// ===========================================================================
// 4. reaction.removed — message_id / channel_id / emoji / actor_id
// ===========================================================================

it('broadcasts reaction.removed with message_id, channel_id, emoji and actor_id', function (): void {
    $spy = registerBroadcastSpyRecorder();

    $channel = bdeChannel(memberIds: ['14106c7e-2907-6a75-01b2-5177e2848fcc']);
    $message = bdeMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef');

    bdeReactionService()->add($message, bdeActor('14106c7e-2907-6a75-01b2-5177e2848fcc'), '👍');
    bdeReactionService()->remove($message, bdeActor('14106c7e-2907-6a75-01b2-5177e2848fcc'), '👍');

    $calls = bdeCallsFor($spy, 'reaction.removed');

    expect($calls)->toHaveCount(1)
        ->and($calls[0]['channelId'])->toBe((string) $channel->getKey())
        ->and($calls[0]['payload']['data']['message_id'])->toBe((string) $message->getKey())
        ->and($calls[0]['payload']['data']['channel_id'])->toBe((string) $channel->getKey())
        ->and($calls[0]['payload']['data']['emoji'])->toBe('👍')
        ->and($calls[0]['payload']['data']['reactor']['id'])->toBe('14106c7e-2907-6a75-01b2-5177e2848fcc')
        // Actor-tag, additive — see above.
        ->and($calls[0]['payload']['chatomactor'])->toBe('user:14106c7e-2907-6a75-01b2-5177e2848fcc');
});

// ===========================================================================
// 5. member.added — channel_id / actor_id / role
// ===========================================================================

it('broadcasts member.added with channel_id, actor_id and role when a member is added', function (): void {
    $spy = registerBroadcastSpyRecorder();

    $channel = bdeChannel();
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => 'ee243325-9b0f-e399-b40e-81d2c98a38b6',
        'channel_role' => MemberRole::Owner,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    bdeChannelService()->addMember(
        channel: $channel,
        actor: bdeActor('5aa6311b-a467-857c-6115-cc755fde29f2'),
        role: MemberRole::Moderator,
        caller: bdeActor('ee243325-9b0f-e399-b40e-81d2c98a38b6'),
    );

    $calls = bdeCallsFor($spy, 'member.added');

    expect($calls)->toHaveCount(1)
        ->and($calls[0]['channelId'])->toBe((string) $channel->getKey())
        ->and($calls[0]['payload']['data']['channel_id'])->toBe((string) $channel->getKey())
        ->and($calls[0]['payload']['data']['member']['id'])->toBe('5aa6311b-a467-857c-6115-cc755fde29f2')
        ->and($calls[0]['payload']['data']['role'])->toBe(MemberRole::Moderator->value);
});

// ===========================================================================
// 6. member.removed — channel_id / actor_id
// ===========================================================================

it('broadcasts member.removed with channel_id and actor_id when a member is removed', function (): void {
    $spy = registerBroadcastSpyRecorder();

    $channel = bdeChannel(memberIds: ['e5298c13-f338-1611-1854-672becf3331d']);

    bdeChannelService()->removeMember($channel, bdeActor('e5298c13-f338-1611-1854-672becf3331d'));

    $calls = bdeCallsFor($spy, 'member.removed');

    expect($calls)->toHaveCount(1)
        ->and($calls[0]['channelId'])->toBe((string) $channel->getKey())
        ->and($calls[0]['payload']['data']['channel_id'])->toBe((string) $channel->getKey())
        ->and($calls[0]['payload']['data']['member']['id'])->toBe('e5298c13-f338-1611-1854-672becf3331d');
});

// ===========================================================================
// 7. message.read — only when the channel type opts into read events
// ===========================================================================

it('keeps a forward read off the shared channel and stages the actor-private watermark', function (): void {
    $spy = registerBroadcastSpyRecorder();

    // 'messaging' ships read_events => true.
    $channel = bdeChannel(memberIds: ['1de9b0a3-0075-ae8c-303e-b420c103c320']);
    $target = bdeMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', ['body' => 'seen']);

    bdeReadReceiptService()->markRead($channel, bdeActor('1de9b0a3-0075-ae8c-303e-b420c103c320'), $target);

    $calls = bdeCallsFor($spy, 'message.read');

    $row = app('db')->table('chatom_outbox_deliveries')->where('consumer_key', 'core.broadcast')->first();
    $snapshot = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
    expect($calls)->toBe([])->and($row->status)->toBe('succeeded')
        ->and($snapshot['envelope']['type'])->toBe('chatom.viewer.read')
        ->and($snapshot['recipient'])->toEqual(['type' => 'user', 'id' => '1de9b0a3-0075-ae8c-303e-b420c103c320'])
        ->and($snapshot['envelope']['data']['last_read_message_id'])->toBe((string) $target->getKey());
});

it('does NOT broadcast message.read when the channel type has readEvents off', function (): void {
    $spy = registerBroadcastSpyRecorder();

    // A custom type identical to messaging but with read events switched off. The
    // subscriber resolves its ChannelTypeRegistry fresh on each dispatch, so
    // rebinding the singleton here is honoured by the fan-out.
    $registry = channelTypesFixture(config('chatom.channel_types', []));
    $registry = channelTypeRegistryFixture($registry, 'silent-reads', (new ChannelTypeDefinition)->with(readEvents: false));
    app()->instance(ChannelTypeRegistry::class, $registry);

    $channel = bdeChannel(type: 'silent-reads', memberIds: ['1de9b0a3-0075-ae8c-303e-b420c103c320']);
    $target = bdeMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', ['body' => 'seen but quiet']);

    bdeReadReceiptService()->markRead($channel, bdeActor('1de9b0a3-0075-ae8c-303e-b420c103c320'), $target);

    // The cursor still advanced (and MessagesRead fired) — but the type opts out of
    // read fan-out, so no message.read crosses the transport.
    expect(bdeCallsFor($spy, 'message.read'))->toBe([]);
});

// ===========================================================================
// 8. ReadReceipt transition — event + broadcast on advance, silence on re-mark
// ===========================================================================

it('fires MessagesRead exactly once on a cursor advance and stays silent on a re-mark', function (): void {
    // Event::fake intercepts MessagesRead BEFORE the subscriber, so this leg asserts
    // only the domain-event side of the transition; the broadcast side is covered by
    // the spy-only test below (the two cannot share one body — a faked event never
    // reaches the subscriber's fan-out).
    Event::fake([MessagesRead::class]);

    $channel = bdeChannel(memberIds: ['1de9b0a3-0075-ae8c-303e-b420c103c320']);
    $target = bdeMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', ['body' => 'first read']);

    // First mark = a real forward transition; re-marking the held position advances
    // nothing, so the event must not repeat (event = transition).
    bdeReadReceiptService()->markRead($channel, bdeActor('1de9b0a3-0075-ae8c-303e-b420c103c320'), $target);
    bdeReadReceiptService()->markRead($channel, bdeActor('1de9b0a3-0075-ae8c-303e-b420c103c320'), $target);

    Event::assertDispatchedTimes(MessagesRead::class, 1);
});

it('stages one private read delivery on a cursor advance and none on a re-mark', function (): void {
    // No Event::fake here, so the real MessagesRead reaches the subscriber and the
    // spy observes the realtime fan-out: the transition broadcasts once, the
    // no-op re-mark broadcasts nothing more.
    $spy = registerBroadcastSpyRecorder();

    $channel = bdeChannel(memberIds: ['1de9b0a3-0075-ae8c-303e-b420c103c320']);
    $target = bdeMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', ['body' => 'first read']);

    bdeReadReceiptService()->markRead($channel, bdeActor('1de9b0a3-0075-ae8c-303e-b420c103c320'), $target);
    bdeReadReceiptService()->markRead($channel, bdeActor('1de9b0a3-0075-ae8c-303e-b420c103c320'), $target);

    expect(bdeCallsFor($spy, 'message.read'))->toBe([])
        ->and(app('db')->table('chatom_outbox_deliveries')->where('consumer_key', 'core.broadcast')->count())->toBe(1);
});

it('neither fires MessagesRead nor broadcasts message.read when re-marking the held position from the start', function (): void {
    Event::fake([MessagesRead::class]);
    $spy = registerBroadcastSpyRecorder();

    $channel = bdeChannel(memberIds: ['1de9b0a3-0075-ae8c-303e-b420c103c320']);
    $target = bdeMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', ['body' => 'already read']);

    // Seed the cursor on the target up front, then re-mark the same position: no
    // transition, so no event and no broadcast.
    ChannelMember::query()
        ->where('channel_id', $channel->getKey())
        ->where('actor_id', '1de9b0a3-0075-ae8c-303e-b420c103c320')
        ->update([
            'last_read_message_id' => $target->getKey(),
            'last_read_position' => $target->position,
        ]);

    bdeReadReceiptService()->markRead($channel, bdeActor('1de9b0a3-0075-ae8c-303e-b420c103c320'), $target);

    Event::assertNotDispatched(MessagesRead::class);
    expect(bdeCallsFor($spy, 'message.read'))->toBe([]);
});

// ===========================================================================
// 9. message.created is NOT duplicated by the subscriber
// ===========================================================================

it('emits exactly one message.created on send and the subscriber never doubles it', function (): void {
    $spy = registerBroadcastSpyRecorder();

    $sender = bdeActor('136304e6-b54e-b7f0-ba31-897fcb5d783a', 'Sender');
    $channel = bdeChannel(memberIds: [(string) $sender->getChatomId()]);

    bdeMessageService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'hello world',
        clientMessageId: 'optimistic-1',
    ));

    // BroadcastMessage owns message.created; the bridge subscriber handles only the
    // mutations and must not re-broadcast a created message.
    $created = bdeCallsFor($spy, 'message.created');

    // The payload carries client_message_id so the UI-SDK can dedupe the optimistic
    // message against the echoed broadcast without flicker (echo is safe).
    expect($created)->toHaveCount(1)
        ->and($created[0]['channelId'])->toBe((string) $channel->getKey())
        ->and($created[0]['payload']['data']['body'])->toBe('hello world')
        ->and($created[0]['payload']['data']['client_message_id'])->toBe('optimistic-1')
        // message.created carries the
        // sender as the actor-tag alongside the existing client_message_id, so the
        // optimistic reconcile keys on (actor_id, client_message_id) — one model
        // across send/reaction/extension. Additive; client_message_id is kept above.
        ->and($created[0]['payload']['chatomactor'])->toBe('user:'.$sender->getChatomId());

    // No mutation events were triggered by a plain send.
    expect(bdeCallsFor($spy, 'message.updated'))->toBe([])
        ->and(bdeCallsFor($spy, 'message.deleted'))->toBe([]);
});

// ===========================================================================
// 10. idempotent reaction re-add does NOT broadcast a second reaction.added
// ===========================================================================

it('does NOT broadcast a second reaction.added on an idempotent re-add', function (): void {
    $spy = registerBroadcastSpyRecorder();

    $channel = bdeChannel(memberIds: ['14106c7e-2907-6a75-01b2-5177e2848fcc']);
    $message = bdeMessage($channel, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef');

    // First add is a real transition; the same actor re-adding the same emoji is an
    // idempotent no-op (event only on transition), so no second fan-out.
    bdeReactionService()->add($message, bdeActor('14106c7e-2907-6a75-01b2-5177e2848fcc'), '👍');
    bdeReactionService()->add($message, bdeActor('14106c7e-2907-6a75-01b2-5177e2848fcc'), '👍');

    expect(bdeCallsFor($spy, 'reaction.added'))->toHaveCount(1);
});
