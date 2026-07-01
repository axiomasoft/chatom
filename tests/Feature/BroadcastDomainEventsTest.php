<?php

declare(strict_types=1);

use Chatom\ChatManager;
use Chatom\Contracts\Chatable;
use Chatom\Contracts\Drivers\BroadcastDriver;
use Chatom\Data\Messages\EditMessageData;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Enums\Members\MemberRole;
use Chatom\Enums\Messages\DeleteScope;
use Chatom\Enums\Messages\MessageStatus;
use Chatom\Enums\Messages\MessageType;
use Chatom\Events\Members\MessagesRead;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Members\ChannelMember;
use Chatom\Models\Messages\Message;
use Chatom\Services\Channels\ChannelService;
use Chatom\Services\Members\ReadReceiptService;
use Chatom\Services\Messages\MessageService;
use Chatom\Services\Reactions\ReactionService;
use Chatom\Support\ChannelTypeDefinition;
use Chatom\Support\ChannelTypeRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

/**
 * Proves the F4 realtime bridge BroadcastDomainEvents: the subscriber registered in
 * ChatomServiceProvider::boot fans each post-commit domain mutation out over the
 * panel's BroadcastDriver. The driver is a spy registered on the singleton
 * ChatManager (the same pattern PanelDriverOverrideTest / MessagePipelineAtomicityTest
 * use) and pointed at by chatom.drivers.broadcast='spy', so a default-panel mutation
 * routes the after-commit fan-out into the spy with the documented event name and
 * payload.
 *
 * Mutations are triggered through the REAL services (MessageService, ReactionService,
 * ChannelService, ReadReceiptService); none of those wrap the event dispatch in an
 * outer transaction the test owns, so DB::afterCommit runs the broadcast synchronously
 * — exactly as the existing after-commit broadcast tests rely on. message.created is
 * NOT this subscriber's job (the BroadcastMessage pipe owns it); the last scenarios
 * pin that send() emits exactly one message.created and the subscriber never doubles it.
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    // Route the default panel's broadcast fan-out into the spy registered below.
    config()->set('chatom.drivers.broadcast', 'spy');
});

// ---------------------------------------------------------------------------
// Fixtures — Chatable stub, channel/member/message helpers, spy driver
// ---------------------------------------------------------------------------

function bdeActor(string|int $id, string $name = 'Actor'): Chatable
{
    return new class($id, $name) implements Chatable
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
        'created_by' => 'creator',
    ]);

    foreach ($memberIds as $userId) {
        ChannelMember::query()->create([
            'channel_id' => $channel->getKey(),
            'user_id' => $userId,
            'channel_role' => MemberRole::Member,
            'joined_at' => now(),
            'notifications' => true,
        ]);
    }

    return $channel;
}

function bdeMessage(Channel $channel, string|int $senderId = 'author', array $attributes = []): Message
{
    return Message::query()->create(array_merge([
        'channel_id' => $channel->getKey(),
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

    $manager->extend('broadcast', 'spy', static function () use ($spy): BroadcastDriver {
        return new class($spy) implements BroadcastDriver
        {
            public function __construct(private readonly stdClass $spy) {}

            public function toChannel(string $channelId, string $event, array $payload): void
            {
                $this->spy->channelCalls[] = [
                    'channelId' => $channelId,
                    'event' => $event,
                    'payload' => $payload,
                ];
            }

            public function toUser(string|int $userId, string $event, array $payload): void {}

            public function toPresence(string $channelId, string $event, array $payload): void {}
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
        static fn (array $call): bool => $call['event'] === $event,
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

    $channel = bdeChannel(memberIds: ['author']);
    $message = bdeMessage($channel, 'author', ['body' => 'before edit']);

    bdeMessageService()->edit($message, new EditMessageData(body: 'after edit'));

    $calls = bdeCallsFor($spy, 'message.updated');

    expect($calls)->toHaveCount(1)
        ->and($calls[0]['channelId'])->toBe((string) $channel->getKey())
        ->and($calls[0]['payload']['id'])->toBe((string) $message->getKey())
        ->and($calls[0]['payload']['channel_id'])->toBe((string) $channel->getKey())
        ->and($calls[0]['payload']['body'])->toBe('after edit')
        ->and($calls[0]['payload']['edited_at'])->not->toBeNull();
});

// ===========================================================================
// 2. message.deleted — delete fans out id / channel_id / scope
// ===========================================================================

it('broadcasts message.deleted with id, channel_id and scope on delete', function (): void {
    $spy = registerBroadcastSpyRecorder();

    $channel = bdeChannel(memberIds: ['author']);
    $message = bdeMessage($channel, 'author');

    bdeMessageService()->delete($message, bdeActor('author'), DeleteScope::Everyone);

    $calls = bdeCallsFor($spy, 'message.deleted');

    expect($calls)->toHaveCount(1)
        ->and($calls[0]['channelId'])->toBe((string) $channel->getKey())
        ->and($calls[0]['payload']['id'])->toBe((string) $message->getKey())
        ->and($calls[0]['payload']['channel_id'])->toBe((string) $channel->getKey())
        ->and($calls[0]['payload']['scope'])->toBe('everyone');
});

// ===========================================================================
// 3. reaction.added — message_id / channel_id / emoji / user_id
// ===========================================================================

it('broadcasts reaction.added with message_id, channel_id, emoji and user_id', function (): void {
    $spy = registerBroadcastSpyRecorder();

    $channel = bdeChannel(memberIds: ['reactor']);
    $message = bdeMessage($channel, 'author');

    bdeReactionService()->add($message, bdeActor('reactor'), '👍');

    $calls = bdeCallsFor($spy, 'reaction.added');

    expect($calls)->toHaveCount(1)
        ->and($calls[0]['channelId'])->toBe((string) $channel->getKey())
        ->and($calls[0]['payload']['message_id'])->toBe((string) $message->getKey())
        ->and($calls[0]['payload']['channel_id'])->toBe((string) $channel->getKey())
        ->and($calls[0]['payload']['emoji'])->toBe('👍')
        ->and($calls[0]['payload']['user_id'])->toBe('reactor')
        // Retrofit (Slice 6a cross-cutting infra): the shared actor-tag rides every
        // mutation payload now, additive — user_id is kept for existing consumers.
        ->and($calls[0]['payload']['actor_id'])->toBe('reactor');
});

// ===========================================================================
// 4. reaction.removed — message_id / channel_id / emoji / user_id
// ===========================================================================

it('broadcasts reaction.removed with message_id, channel_id, emoji and user_id', function (): void {
    $spy = registerBroadcastSpyRecorder();

    $channel = bdeChannel(memberIds: ['reactor']);
    $message = bdeMessage($channel, 'author');

    bdeReactionService()->add($message, bdeActor('reactor'), '👍');
    bdeReactionService()->remove($message, bdeActor('reactor'), '👍');

    $calls = bdeCallsFor($spy, 'reaction.removed');

    expect($calls)->toHaveCount(1)
        ->and($calls[0]['channelId'])->toBe((string) $channel->getKey())
        ->and($calls[0]['payload']['message_id'])->toBe((string) $message->getKey())
        ->and($calls[0]['payload']['channel_id'])->toBe((string) $channel->getKey())
        ->and($calls[0]['payload']['emoji'])->toBe('👍')
        ->and($calls[0]['payload']['user_id'])->toBe('reactor')
        // Retrofit (Slice 6a cross-cutting infra): actor-tag, additive — see above.
        ->and($calls[0]['payload']['actor_id'])->toBe('reactor');
});

// ===========================================================================
// 5. member.added — channel_id / user_id / role
// ===========================================================================

it('broadcasts member.added with channel_id, user_id and role when a member is added', function (): void {
    $spy = registerBroadcastSpyRecorder();

    $channel = bdeChannel();

    bdeChannelService()->addMember($channel, bdeActor('newcomer'), MemberRole::Moderator);

    $calls = bdeCallsFor($spy, 'member.added');

    expect($calls)->toHaveCount(1)
        ->and($calls[0]['channelId'])->toBe((string) $channel->getKey())
        ->and($calls[0]['payload']['channel_id'])->toBe((string) $channel->getKey())
        ->and($calls[0]['payload']['user_id'])->toBe('newcomer')
        ->and($calls[0]['payload']['role'])->toBe(MemberRole::Moderator->value);
});

// ===========================================================================
// 6. member.removed — channel_id / user_id
// ===========================================================================

it('broadcasts member.removed with channel_id and user_id when a member is removed', function (): void {
    $spy = registerBroadcastSpyRecorder();

    $channel = bdeChannel(memberIds: ['leaver']);

    bdeChannelService()->removeMember($channel, bdeActor('leaver'));

    $calls = bdeCallsFor($spy, 'member.removed');

    expect($calls)->toHaveCount(1)
        ->and($calls[0]['channelId'])->toBe((string) $channel->getKey())
        ->and($calls[0]['payload']['channel_id'])->toBe((string) $channel->getKey())
        ->and($calls[0]['payload']['user_id'])->toBe('leaver');
});

// ===========================================================================
// 7. message.read — only when the channel type opts into read events
// ===========================================================================

it('broadcasts message.read on a forward read when the channel type has readEvents on', function (): void {
    $spy = registerBroadcastSpyRecorder();

    // 'messaging' ships read_events => true.
    $channel = bdeChannel(memberIds: ['reader']);
    $target = bdeMessage($channel, 'author', ['body' => 'seen']);

    bdeReadReceiptService()->markRead($channel, bdeActor('reader'), $target);

    $calls = bdeCallsFor($spy, 'message.read');

    expect($calls)->toHaveCount(1)
        ->and($calls[0]['channelId'])->toBe((string) $channel->getKey())
        ->and($calls[0]['payload']['channel_id'])->toBe((string) $channel->getKey())
        ->and($calls[0]['payload']['reader_id'])->toBe('reader')
        ->and($calls[0]['payload']['last_read_message_id'])->toBe((string) $target->getKey());
});

it('does NOT broadcast message.read when the channel type has readEvents off', function (): void {
    $spy = registerBroadcastSpyRecorder();

    // A custom type identical to messaging but with read events switched off. The
    // subscriber resolves its ChannelTypeRegistry fresh on each dispatch, so
    // rebinding the singleton here is honoured by the fan-out.
    $registry = ChannelTypeRegistry::fromConfig(config('chatom.channel_types', []));
    $registry->register(
        type: 'silent-reads',
        definition: (new ChannelTypeDefinition)->with(readEvents: false),
    );
    app()->instance(ChannelTypeRegistry::class, $registry);

    $channel = bdeChannel(type: 'silent-reads', memberIds: ['reader']);
    $target = bdeMessage($channel, 'author', ['body' => 'seen but quiet']);

    bdeReadReceiptService()->markRead($channel, bdeActor('reader'), $target);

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

    $channel = bdeChannel(memberIds: ['reader']);
    $target = bdeMessage($channel, 'author', ['body' => 'first read']);

    // First mark = a real forward transition; re-marking the held position advances
    // nothing, so the event must not repeat (event = transition).
    bdeReadReceiptService()->markRead($channel, bdeActor('reader'), $target);
    bdeReadReceiptService()->markRead($channel, bdeActor('reader'), $target);

    Event::assertDispatchedTimes(MessagesRead::class, 1);
});

it('broadcasts message.read exactly once on a cursor advance and not again on a re-mark', function (): void {
    // No Event::fake here, so the real MessagesRead reaches the subscriber and the
    // spy observes the realtime fan-out: the transition broadcasts once, the
    // no-op re-mark broadcasts nothing more.
    $spy = registerBroadcastSpyRecorder();

    $channel = bdeChannel(memberIds: ['reader']);
    $target = bdeMessage($channel, 'author', ['body' => 'first read']);

    bdeReadReceiptService()->markRead($channel, bdeActor('reader'), $target);
    bdeReadReceiptService()->markRead($channel, bdeActor('reader'), $target);

    expect(bdeCallsFor($spy, 'message.read'))->toHaveCount(1);
});

it('neither fires MessagesRead nor broadcasts message.read when re-marking the held position from the start', function (): void {
    Event::fake([MessagesRead::class]);
    $spy = registerBroadcastSpyRecorder();

    $channel = bdeChannel(memberIds: ['reader']);
    $target = bdeMessage($channel, 'author', ['body' => 'already read']);

    // Seed the cursor on the target up front, then re-mark the same position: no
    // transition, so no event and no broadcast.
    ChannelMember::query()
        ->where('channel_id', $channel->getKey())
        ->where('user_id', 'reader')
        ->update(['last_read_message_id' => $target->getKey()]);

    bdeReadReceiptService()->markRead($channel, bdeActor('reader'), $target);

    Event::assertNotDispatched(MessagesRead::class);
    expect(bdeCallsFor($spy, 'message.read'))->toBe([]);
});

// ===========================================================================
// 9. message.created is NOT duplicated by the subscriber
// ===========================================================================

it('emits exactly one message.created on send and the subscriber never doubles it', function (): void {
    $spy = registerBroadcastSpyRecorder();

    $sender = bdeActor('sender-1', 'Sender');
    $channel = bdeChannel(memberIds: [(string) $sender->getChatomId()]);

    bdeMessageService()->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'hello world',
        clientMessageId: 'optimistic-1',
    ));

    // BroadcastMessage owns message.created; the F4 subscriber handles only the
    // mutations and must not re-broadcast a created message.
    $created = bdeCallsFor($spy, 'message.created');

    // The payload carries client_message_id so the UI-SDK can dedupe the optimistic
    // message against the echoed broadcast without flicker (echo is safe).
    expect($created)->toHaveCount(1)
        ->and($created[0]['channelId'])->toBe((string) $channel->getKey())
        ->and($created[0]['payload']['body'])->toBe('hello world')
        ->and($created[0]['payload']['client_message_id'])->toBe('optimistic-1')
        // Retrofit (Slice 6a cross-cutting infra): message.created carries the
        // sender as the actor-tag alongside the existing client_message_id, so the
        // optimistic reconcile keys on (actor_id, client_message_id) — one model
        // across send/reaction/extension. Additive; client_message_id is kept above.
        ->and($created[0]['payload']['actor_id'])->toBe((string) $sender->getChatomId());

    // No mutation events were triggered by a plain send.
    expect(bdeCallsFor($spy, 'message.updated'))->toBe([])
        ->and(bdeCallsFor($spy, 'message.deleted'))->toBe([]);
});

// ===========================================================================
// 10. idempotent reaction re-add does NOT broadcast a second reaction.added
// ===========================================================================

it('does NOT broadcast a second reaction.added on an idempotent re-add', function (): void {
    $spy = registerBroadcastSpyRecorder();

    $channel = bdeChannel(memberIds: ['reactor']);
    $message = bdeMessage($channel, 'author');

    // First add is a real transition; the same actor re-adding the same emoji is an
    // idempotent no-op (F1 canon: event only on transition), so no second fan-out.
    bdeReactionService()->add($message, bdeActor('reactor'), '👍');
    bdeReactionService()->add($message, bdeActor('reactor'), '👍');

    expect(bdeCallsFor($spy, 'reaction.added'))->toHaveCount(1);
});
