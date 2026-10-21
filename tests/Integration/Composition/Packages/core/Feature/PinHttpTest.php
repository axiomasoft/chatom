<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Models\Message;
use Chatom\Pins\Events\MessagePinned;
use Chatom\Pins\Events\MessageUnpinned;
use Chatom\Pins\Models\Pin;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;

/**
 * Drives the chatom Pins HTTP slice end-to-end against the real
 * registered routes on SQLite + Null drivers, mirroring HttpAccessLayerTest and
 * ErrorContractTest: a header-driven ActorProvider bound via config reads the
 * acting actor identifier from X-Chatom-Actor, so each request acts as a distinct
 * subject. The three endpoints under test are:
 *
 *   - POST   messages/{message}/pin   (chatom.pins.store    -> 201 PinResource)
 *   - DELETE messages/{message}/pin   (chatom.pins.destroy  -> 204)
 *   - GET    channels/{channel}/pins  (chatom.channels.pins -> 200 collection)
 *
 * The PinMessage grant is held by owner/moderator in every default preset, NOT by
 * member/guest (ChannelTypePresets). So an owner/moderator pins; a seated member
 * is refused with action_not_allowed (403); an outsider with not_a_member (403).
 */
uses(RefreshDatabase::class);

// ---------------------------------------------------------------------------
// Test actor wiring — a header-driven ActorProvider bound via config
// ---------------------------------------------------------------------------

function pinHttpActor(string|int $id): Actor
{
    return new class($id) implements Actor
    {
        public function __construct(
            private readonly string|int $id,
        ) {}

        public function getChatomId(): string|int
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return 'Actor '.$this->id;
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

beforeEach(function (): void {
    $resolver = new class implements ActorProvider
    {
        use ProvidesTestActorType;

        public function fromRequest(Request $request): ?Actor
        {
            $id = $request->header('X-Chatom-Actor');

            return $id === null || $id === '' ? null : pinHttpActor($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return pinHttpActor($id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);

    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

// ---------------------------------------------------------------------------
// Helpers — request headers, routes, channel/member/message fixtures
// ---------------------------------------------------------------------------

/**
 * @return array<string, string>
 */
function pinHeaders(string|int $actorId): array
{
    return ['X-Chatom-Actor' => (string) $actorId];
}

function pinUrl(string $name, array $parameters = []): string
{
    return route('chatom.'.$name, $parameters);
}

/**
 * A persisted channel of the given type with the actor seated at the given role.
 */
function pinChannelWithMember(
    string|int $actorId,
    string $type = 'messaging',
    MemberRole $role = MemberRole::Owner,
): Channel {
    $channel = Channel::query()->create([
        'type' => $type,
        'name' => null,
        'created_by_type' => 'user', 'created_by_id' => 'c1acd519-2d4c-7b0f-b3fd-bf11e1a0542b',
    ]);

    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => $actorId,
        'channel_role' => $role,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    return $channel;
}

/**
 * Seat an additional member at the given role on an existing channel.
 */
function pinSeat(Channel $channel, string|int $actorId, MemberRole $role): ChannelMember
{
    return ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => $actorId,
        'channel_role' => $role,
        'joined_at' => now(),
        'notifications' => true,
    ]);
}

function pinMessage(Channel $channel, string|int $senderId = '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', string $body = 'pin me'): Message
{
    return Message::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_type' => 'user', 'sender_id' => $senderId,
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
        'body' => $body,
    ]);
}

// ===========================================================================
// 1. pin happy — owner/moderator pins -> 201 PinResource + a pin row
// ===========================================================================

it('lets an owner pin a message: 201 with the PinResource shape and a pin row', function (): void {
    $channel = pinChannelWithMember('25f2b827-1f7f-fa7e-5a33-96421f54155f', type: 'messaging', role: MemberRole::Owner);
    $message = pinMessage($channel);

    $response = $this->postJson(
        pinUrl('pins.store', ['message' => $message->getKey()]),
        [],
        pinHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'),
    );

    $response->assertCreated()
        ->assertJsonStructure(['data' => ['id', 'channel_id', 'message_id', 'pinned_by', 'pinned_at']])
        ->assertJsonPath('data.channel_id', (string) $channel->getKey())
        ->assertJsonPath('data.message_id', (string) $message->getKey())
        ->assertJsonPath('data.pinned_by.id', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    expect(Pin::query()
        ->where('channel_id', $channel->getKey())
        ->where('message_id', $message->getKey())
        ->where('pinned_by_id', '25f2b827-1f7f-fa7e-5a33-96421f54155f')
        ->count())->toBe(1);
});

it('lets a moderator pin a message: 201 (moderator holds the PinMessage grant)', function (): void {
    $channel = pinChannelWithMember('d9f32dfe-9070-19c5-878e-32ec0319f32c', type: 'messaging', role: MemberRole::Moderator);
    $message = pinMessage($channel);

    $this->postJson(
        pinUrl('pins.store', ['message' => $message->getKey()]),
        [],
        pinHeaders('d9f32dfe-9070-19c5-878e-32ec0319f32c'),
    )->assertCreated()
        ->assertJsonPath('data.pinned_by.id', 'd9f32dfe-9070-19c5-878e-32ec0319f32c');

    expect(Pin::query()->where('message_id', $message->getKey())->count())->toBe(1);
});

// ===========================================================================
// 2. pin grant denial — a seated member without the grant -> 403 action_not_allowed
// ===========================================================================

it('403s action_not_allowed when a member without the PinMessage grant pins', function (): void {
    // messaging member grants: send/edit_own/delete_own/add_reaction — NO pin_message.
    $channel = pinChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148', type: 'messaging', role: MemberRole::Member);
    $message = pinMessage($channel);

    $this->postJson(
        pinUrl('pins.store', ['message' => $message->getKey()]),
        [],
        pinHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertStatus(403)
        ->assertJson(['code' => 'action_not_allowed']);

    expect(Pin::query()->where('message_id', $message->getKey())->count())->toBe(0);
});

// ===========================================================================
// 3. pin non-member — an outsider -> 403 not_a_member
// ===========================================================================

it('404s message_not_found when an outsider pins a message of a channel it cannot view', function (): void {
    $channel = pinChannelWithMember('25f2b827-1f7f-fa7e-5a33-96421f54155f', type: 'messaging', role: MemberRole::Owner);
    $message = pinMessage($channel);

    $this->postJson(
        pinUrl('pins.store', ['message' => $message->getKey()]),
        [],
        pinHeaders('bed945e0-718a-8762-91b2-2dd13f70586a'),
    )->assertStatus(404)
        ->assertJson(['code' => 'message_not_found']);

    expect(Pin::query()->where('message_id', $message->getKey())->count())->toBe(0);
});

// ===========================================================================
// 4. pin unknown message -> 404 message_not_found
// ===========================================================================

it('404s message_not_found when pinning an unknown message', function (): void {
    pinChannelWithMember('25f2b827-1f7f-fa7e-5a33-96421f54155f', type: 'messaging', role: MemberRole::Owner);

    $this->postJson(
        pinUrl('pins.store', ['message' => '478a8386-de95-2e6b-726d-6b893744e983']),
        [],
        pinHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'),
    )->assertStatus(404)
        ->assertJson(['code' => 'message_not_found']);

    expect(Pin::query()->count())->toBe(0);
});

// ===========================================================================
// 5. idempotency — a repeated pin keeps a single row and still succeeds
// ===========================================================================

it('is idempotent: a repeated pin of the same message keeps a single row', function (): void {
    $channel = pinChannelWithMember('25f2b827-1f7f-fa7e-5a33-96421f54155f', type: 'messaging', role: MemberRole::Owner);
    $message = pinMessage($channel);

    $first = $this->postJson(
        pinUrl('pins.store', ['message' => $message->getKey()]),
        [],
        pinHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'),
    );
    $first->assertCreated();

    $second = $this->postJson(
        pinUrl('pins.store', ['message' => $message->getKey()]),
        [],
        pinHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'),
    );
    $second->assertCreated();

    // The second pin returns the same row, not a duplicate.
    expect($second->json('data.id'))->toBe($first->json('data.id'))
        ->and(Pin::query()->where('message_id', $message->getKey())->count())->toBe(1);
});

// ===========================================================================
// 6. unpin happy — a grant holder unpins -> 204 + the row is gone
// ===========================================================================

it('lets an owner unpin a pin: 204 and the pin row is removed', function (): void {
    $channel = pinChannelWithMember('25f2b827-1f7f-fa7e-5a33-96421f54155f', type: 'messaging', role: MemberRole::Owner);
    $message = pinMessage($channel);

    Pin::query()->create([
        'channel_id' => $channel->getKey(),
        'message_id' => $message->getKey(),
        'pinned_by_type' => 'user',
        'pinned_by_id' => '25f2b827-1f7f-fa7e-5a33-96421f54155f',
        'pinned_at' => now(),
    ]);

    $this->deleteJson(
        pinUrl('pins.destroy', ['message' => $message->getKey()]),
        [],
        pinHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'),
    )->assertNoContent();

    expect(Pin::query()->where('message_id', $message->getKey())->count())->toBe(0);
});

// ===========================================================================
// 7. unpin no-op — unpinning a non-pin -> 204, no side effects
// ===========================================================================

it('unpins an unpinned message as a no-op: 204, no rows touched, no event', function (): void {
    Event::fake([MessageUnpinned::class]);

    $channel = pinChannelWithMember('25f2b827-1f7f-fa7e-5a33-96421f54155f', type: 'messaging', role: MemberRole::Owner);
    $message = pinMessage($channel);

    // No pin row exists for this message.
    $this->deleteJson(
        pinUrl('pins.destroy', ['message' => $message->getKey()]),
        [],
        pinHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'),
    )->assertNoContent();

    expect(Pin::query()->count())->toBe(0);

    // Event = state transition: nothing was deleted, so MessageUnpinned must NOT fire.
    Event::assertNotDispatched(MessageUnpinned::class);
});

// ===========================================================================
// 8. unpin grant denial — a member without the grant -> 403 action_not_allowed
// ===========================================================================

it('403s action_not_allowed when a member without the grant unpins', function (): void {
    $channel = pinChannelWithMember('25f2b827-1f7f-fa7e-5a33-96421f54155f', type: 'messaging', role: MemberRole::Owner);
    $member = pinSeat($channel, '717982dd-6ff5-72fd-8e4c-2d9ceb205148', MemberRole::Member);
    $message = pinMessage($channel);

    // Pinned by the owner; the member must not be able to unpin it.
    Pin::query()->create([
        'channel_id' => $channel->getKey(),
        'message_id' => $message->getKey(),
        'pinned_by_type' => 'user',
        'pinned_by_id' => '25f2b827-1f7f-fa7e-5a33-96421f54155f',
        'pinned_at' => now(),
    ]);

    expect($member->channel_role)->toBe(MemberRole::Member);

    $this->deleteJson(
        pinUrl('pins.destroy', ['message' => $message->getKey()]),
        [],
        pinHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertStatus(403)
        ->assertJson(['code' => 'action_not_allowed']);

    // The grant denial leaves the pin in place.
    expect(Pin::query()->where('message_id', $message->getKey())->count())->toBe(1);
});

// ===========================================================================
// 9. list happy — a member lists channel pins -> 200, newest-first, message included
// ===========================================================================

it('lists no pin of a hidden, pending or deleted message, as history shows none of them', function (): void {
    $channel = pinChannelWithMember('25f2b827-1f7f-fa7e-5a33-96421f54155f', type: 'messaging', role: MemberRole::Owner);
    pinSeat($channel, '16f527f2-2123-88d1-43c3-d92dbc38ddc2', MemberRole::Member);
    $shown = pinMessage($channel, body: 'shown');
    $hidden = pinMessage($channel, body: 'hidden by a moderator');
    $pending = pinMessage($channel, body: 'held for approval');
    $deleted = pinMessage($channel, body: 'deleted');

    foreach ([$shown, $hidden, $pending, $deleted] as $message) {
        Pin::query()->create(['channel_id' => $channel->getKey(), 'message_id' => $message->getKey(), 'pinned_by_type' => 'user', 'pinned_by_id' => '25f2b827-1f7f-fa7e-5a33-96421f54155f', 'pinned_at' => now()]);
    }

    $hidden->forceFill(['status' => MessageStatus::Hidden])->save();
    $pending->forceFill(['status' => MessageStatus::Pending])->save();
    $deleted->delete();

    $response = $this->getJson(pinUrl('channels.pins', ['channel' => $channel->getKey()]), pinHeaders('16f527f2-2123-88d1-43c3-d92dbc38ddc2'))->assertOk();

    expect(collect($response->json('data'))->pluck('message.id')->all())->toBe([(string) $shown->getKey()])
        ->and((string) $response->getContent())->not->toContain('hidden by a moderator')->not->toContain('held for approval');
});

it('lists a channel pins for a member: 200, pinned_at desc, with the message and a cursor form', function (): void {
    $channel = pinChannelWithMember('25f2b827-1f7f-fa7e-5a33-96421f54155f', type: 'messaging', role: MemberRole::Owner);
    pinSeat($channel, '16f527f2-2123-88d1-43c3-d92dbc38ddc2', MemberRole::Member);

    $older = pinMessage($channel, body: 'older');
    $newer = pinMessage($channel, body: 'newer');

    // Distinct pinned_at so the desc order is deterministic.
    Pin::query()->create([
        'channel_id' => $channel->getKey(),
        'message_id' => $older->getKey(),
        'pinned_by_type' => 'user',
        'pinned_by_id' => '25f2b827-1f7f-fa7e-5a33-96421f54155f',
        'pinned_at' => now()->subMinutes(5),
    ]);
    Pin::query()->create([
        'channel_id' => $channel->getKey(),
        'message_id' => $newer->getKey(),
        'pinned_by_type' => 'user',
        'pinned_by_id' => '25f2b827-1f7f-fa7e-5a33-96421f54155f',
        'pinned_at' => now(),
    ]);

    $response = $this->getJson(
        pinUrl('channels.pins', ['channel' => $channel->getKey()]),
        pinHeaders('16f527f2-2123-88d1-43c3-d92dbc38ddc2'),
    );

    $response->assertOk()
        // The cursor-paginated collection form other list endpoints share.
        ->assertJsonStructure([
            'data' => [['id', 'channel_id', 'message_id', 'pinned_by', 'pinned_at', 'message' => ['id', 'body']]],
            'links' => ['first', 'last', 'prev', 'next'],
            'meta' => ['path', 'per_page', 'next_cursor', 'prev_cursor'],
        ]);

    $messageIds = collect($response->json('data'))->pluck('message_id')->all();

    // Newest pin first, both pins present, the nested message is the pinned one.
    expect($messageIds)->toBe([(string) $newer->getKey(), (string) $older->getKey()])
        ->and($response->json('data.0.message.body'))->toBe('newer')
        ->and($response->json('data.1.message.body'))->toBe('older');
});

// ===========================================================================
// 10. list non-member — an outsider -> 403 not_a_member
// ===========================================================================

it('404s channel_not_found listing channel pins as an outsider', function (): void {
    $channel = pinChannelWithMember('25f2b827-1f7f-fa7e-5a33-96421f54155f', type: 'messaging', role: MemberRole::Owner);

    $this->getJson(
        pinUrl('channels.pins', ['channel' => $channel->getKey()]),
        pinHeaders('bed945e0-718a-8762-91b2-2dd13f70586a'),
    )->assertStatus(404)
        ->assertJson(['code' => 'channel_not_found']);
});

it('404s channel_not_found listing pins of an unknown channel', function (): void {
    $this->getJson(
        pinUrl('channels.pins', ['channel' => 'b6957d04-6266-83da-3854-974e02e35fdd']),
        pinHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'),
    )->assertStatus(404)
        ->assertJson(['code' => 'channel_not_found']);
});

// ===========================================================================
// 11. events — MessagePinned on pin, MessageUnpinned on unpin
// ===========================================================================

it('dispatches MessagePinned when a message is pinned', function (): void {
    Event::fake([MessagePinned::class]);

    $channel = pinChannelWithMember('25f2b827-1f7f-fa7e-5a33-96421f54155f', type: 'messaging', role: MemberRole::Owner);
    $message = pinMessage($channel);

    $this->postJson(
        pinUrl('pins.store', ['message' => $message->getKey()]),
        [],
        pinHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'),
    )->assertCreated();

    Event::assertDispatched(MessagePinned::class, function (MessagePinned $event) use ($channel, $message): bool {
        return $event->pin->channel->value === (string) $channel->getKey()
            && $event->pin->message->value === (string) $message->getKey();
    });
});

it('dispatches MessageUnpinned when a message is unpinned', function (): void {
    $channel = pinChannelWithMember('25f2b827-1f7f-fa7e-5a33-96421f54155f', type: 'messaging', role: MemberRole::Owner);
    $message = pinMessage($channel);

    Pin::query()->create([
        'channel_id' => $channel->getKey(),
        'message_id' => $message->getKey(),
        'pinned_by_type' => 'user',
        'pinned_by_id' => '25f2b827-1f7f-fa7e-5a33-96421f54155f',
        'pinned_at' => now(),
    ]);

    Event::fake([MessageUnpinned::class]);

    $this->deleteJson(
        pinUrl('pins.destroy', ['message' => $message->getKey()]),
        [],
        pinHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'),
    )->assertNoContent();

    Event::assertDispatched(MessageUnpinned::class, function (MessageUnpinned $event) use ($channel, $message): bool {
        return $event->channel->value === (string) $channel->getKey()
            && $event->message->value === (string) $message->getKey()
            && $event->actor->id === '25f2b827-1f7f-fa7e-5a33-96421f54155f';
    });
});

// ===========================================================================
// 12. idempotent pin — MessagePinned fires once (on the transition), not per request
// ===========================================================================

it('dispatches MessagePinned once on the transition and not again on an idempotent repeat', function (): void {
    Event::fake([MessagePinned::class]);

    $channel = pinChannelWithMember('25f2b827-1f7f-fa7e-5a33-96421f54155f', type: 'messaging', role: MemberRole::Owner);
    $message = pinMessage($channel);

    // First pin creates the row — a real state transition.
    $this->postJson(
        pinUrl('pins.store', ['message' => $message->getKey()]),
        [],
        pinHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'),
    )->assertCreated();

    Event::assertDispatchedTimes(MessagePinned::class, 1);

    // Second pin is idempotent on the row and still succeeds (201, same pin), but it
    // is NOT a state transition, so MessagePinned must NOT fire again.
    $this->postJson(
        pinUrl('pins.store', ['message' => $message->getKey()]),
        [],
        pinHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'),
    )->assertCreated();

    // No duplicate row was created by the second request.
    expect(Pin::query()->where('message_id', $message->getKey())->count())->toBe(1);

    // Event = state transition: two requests, one created row => exactly one event
    // (mirrors PresenceService firing PresenceChanged only on the real edge).
    Event::assertDispatchedTimes(MessagePinned::class, 1);
});
