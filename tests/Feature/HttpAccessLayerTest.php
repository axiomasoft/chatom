<?php

declare(strict_types=1);

use Chatom\Contracts\Chatable;
use Chatom\Contracts\UserResolver;
use Chatom\Data\Channels\CreateChannelData;
use Chatom\Enums\Members\MemberRole;
use Chatom\Enums\Messages\MessageStatus;
use Chatom\Enums\Messages\MessageType;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Members\ChannelMember;
use Chatom\Models\Messages\Message;
use Chatom\Models\Reactions\Reaction;
use Chatom\Services\Channels\ChannelService;
use Chatom\Support\Config;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * Drives the chatom HTTP access layer (Unit 9c) end-to-end against the real
 * registered routes (prefix Config::routePrefix() = api/v1/chatom) on SQLite +
 * Null drivers: the ResolveChatomUser middleware (401 on an unresolved actor),
 * the thin REST controllers, the FormRequests (422 on a missing field), the
 * Resources (shape + no internal leakage), the policies (403 on a non-member /
 * insufficient grant), and the domain-exception -> 4xx mapping (404/403/429/413).
 *
 * Acting Chatable: the package owns no users table, so a test UserResolver
 * (HeaderUserResolver) is bound through config('chatom.user.resolver'). It reads
 * the actor id from the X-Chatom-Actor header, so each request can act as a
 * different Chatable; absence of the header yields a null actor -> a hard 401.
 */
uses(RefreshDatabase::class);

// ---------------------------------------------------------------------------
// Test actor wiring — a header-driven UserResolver bound via config
// ---------------------------------------------------------------------------

/**
 * A minimal Chatable carrying an id (mirrors the production IdChatable but kept
 * local so the tests do not depend on an internal HTTP adapter).
 */
function httpActor(string|int $id): Chatable
{
    return new class($id) implements Chatable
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

/**
 * Bind a UserResolver that resolves the acting Chatable from the X-Chatom-Actor
 * request header. With no header the actor is null, exercising the middleware's
 * 401 path. Bound through config('chatom.user.resolver') exactly as a headless
 * consumer would wire its own resolver.
 */
beforeEach(function (): void {
    $resolver = new class implements UserResolver
    {
        public function resolveFromRequest(Request $request): ?Chatable
        {
            $id = $request->header('X-Chatom-Actor');

            return $id === null || $id === '' ? null : httpActor($id);
        }

        public function resolveById(string|int $id): ?Chatable
        {
            return httpActor($id);
        }
    };

    config()->set('chatom.user.resolver', $resolver::class);
    app()->instance($resolver::class, $resolver);

    // The default broadcast driver in config is 'null' already; keep side-effect
    // pipes silent (no echo/redis in the package scaffold).
    config()->set('chatom.drivers.broadcast', 'null');
});

// ---------------------------------------------------------------------------
// Helpers — request actor header, routes, channel/member fixtures
// ---------------------------------------------------------------------------

/**
 * The JSON request headers for acting as a given actor id.
 *
 * @return array<string, string>
 */
function actingHeaders(string|int $actorId): array
{
    return ['X-Chatom-Actor' => (string) $actorId];
}

/**
 * The fully-qualified URL for a chatom route name, honouring the configured
 * prefix without hardcoding it in every test.
 */
function chatomUrl(string $name, array $parameters = []): string
{
    return route('chatom.'.$name, $parameters);
}

function channelSvc(): ChannelService
{
    return app(ChannelService::class);
}

/**
 * A persisted channel of the given type with the actor seated at the given role
 * (the creator is seated as Owner by create(); pass a distinct creator to seat
 * the actor as a plain Member).
 */
function channelWithMember(
    string|int $actorId,
    string $type = 'messaging',
    MemberRole $role = MemberRole::Member,
    ?string $name = null,
): Channel {
    $channel = Channel::query()->create([
        'type' => $type,
        'name' => $name,
        'created_by' => 'creator-x',
    ]);

    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'user_id' => $actorId,
        'channel_role' => $role,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    return $channel;
}

// ===========================================================================
// routes — registration and at least one responding route
// ===========================================================================

it('registers the chatom.* route names under the configured prefix', function (): void {
    $names = collect(Route::getRoutes()->getRoutes())
        ->map(fn ($route): ?string => $route->getName())
        ->filter(fn (?string $name): bool => $name !== null && str_starts_with($name, 'chatom.'))
        ->values();

    expect($names)->toContain(
        'chatom.channels.index',
        'chatom.channels.store',
        'chatom.channels.show',
        'chatom.messages.store',
        'chatom.reactions.store',
        'chatom.reads.store',
        'chatom.typing.start',
        'chatom.presence.heartbeat',
    );

    // Every chatom route lives under the configured prefix.
    $prefix = Config::routePrefix();
    $channelsRoute = Route::getRoutes()->getByName('chatom.channels.index');
    expect($channelsRoute->uri())->toStartWith($prefix);
});

it('responds on a protected route for a resolved actor (channels index)', function (): void {
    $response = $this->getJson(chatomUrl('channels.index'), actingHeaders('viewer'));

    $response->assertOk()->assertJsonStructure(['data']);
});

// ===========================================================================
// middleware — unresolved actor on a protected route is a hard 401
// ===========================================================================

it('401s a protected route when no actor can be resolved', function (): void {
    // No X-Chatom-Actor header => the resolver returns null => middleware 401s.
    $this->getJson(chatomUrl('channels.index'))
        ->assertStatus(401)
        ->assertJson(['error' => 'unauthenticated']);
});

it('401s a write route too when no actor can be resolved', function (): void {
    $this->postJson(chatomUrl('channels.store'), ['type' => 'messaging'])
        ->assertStatus(401)
        ->assertJson(['error' => 'unauthenticated']);
});

// ===========================================================================
// POST messages (store)
// ===========================================================================

it('lets a member post a message: 201 with the MessageResource shape', function (): void {
    $channel = channelWithMember('member-1');

    $response = $this->postJson(
        chatomUrl('messages.store', ['channel' => $channel->getKey()]),
        ['body' => '  hello  world  '],
        actingHeaders('member-1'),
    );

    $response->assertCreated()
        ->assertJsonStructure(['data' => [
            'id', 'channel_id', 'sender_id', 'type', 'status', 'body', 'silent',
            'reply_to_id', 'parent_id', 'reply_count', 'reaction_summary',
            'created_at', 'updated_at',
        ]])
        ->assertJsonPath('data.channel_id', (string) $channel->getKey())
        ->assertJsonPath('data.sender_id', 'member-1')
        ->assertJsonPath('data.type', MessageType::Regular->value)
        // The derived plaintext is verbatim (only trimmed) — inner runs of
        // whitespace are PRESERVED, no longer collapsed.
        ->assertJsonPath('data.body', 'hello  world');

    expect(Message::query()->count())->toBe(1);
});

it('accepts a structured content document and returns it on the MessageResource', function (): void {
    $channel = channelWithMember('member-1');

    // NOTE: each request string passes through Laravel's global TrimStrings
    // middleware, so per-node edge whitespace would be trimmed off the wire. We
    // therefore assert on text whose whitespace is internal-only (preserved) and
    // a mention rendered from its label — proving the doc is stored verbatim and
    // body is the server-derived projection, without testing TrimStrings.
    $content = [
        'type' => 'doc',
        'content' => [
            ['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => 'hello there'],
            ]],
            ['type' => 'paragraph', 'content' => [
                ['type' => 'mention', 'attrs' => ['userId' => 'bob', 'label' => '@Bob']],
            ]],
        ],
    ];

    $response = $this->postJson(
        chatomUrl('messages.store', ['channel' => $channel->getKey()]),
        ['content' => $content],
        actingHeaders('member-1'),
    );

    $response->assertCreated()
        ->assertJsonPath('data.content.type', 'doc')
        ->assertJsonPath('data.content.schemaVersion', 1)
        // server-derived plaintext projection, blocks joined with a blank line
        ->assertJsonPath('data.body', "hello there\n\n@Bob");

    $stored = Message::query()->firstOrFail();
    expect($stored->content['content'])->toBe($content['content']);
});

it('422s a content document that fails the write-boundary node allowlist', function (): void {
    $channel = channelWithMember('member-1');

    $this->postJson(
        chatomUrl('messages.store', ['channel' => $channel->getKey()]),
        ['content' => [
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']],
                ]],
            ],
        ]],
        actingHeaders('member-1'),
    )->assertStatus(422)
        // The HTTP error code is the class-basename mapping (message_rejected); the
        // precise content_invalid:* detail is now surfaced as a distinct `reason`
        // field (Phase 7 OQ) so a client can branch on the specific cause.
        ->assertJson(['error' => 'message_rejected'])
        ->assertJsonPath('reason', 'content_invalid:link_protocol_not_allowed:javascript');

    expect(Message::query()->count())->toBe(0);
});

it('403s a non-member posting to a channel', function (): void {
    $channel = channelWithMember('member-1');

    $this->postJson(
        chatomUrl('messages.store', ['channel' => $channel->getKey()]),
        ['body' => 'let me in'],
        actingHeaders('outsider'),
    )->assertStatus(403);

    expect(Message::query()->count())->toBe(0);
});

it('429s a too-soon second send under slow mode, with a Retry-After header', function (): void {
    // 'support' ships slow_mode_seconds = 5 and grants member send_message.
    $channel = channelWithMember('member-1', type: 'support');

    $first = $this->postJson(
        chatomUrl('messages.store', ['channel' => $channel->getKey()]),
        ['body' => 'first'],
        actingHeaders('member-1'),
    );
    $first->assertCreated();

    $second = $this->postJson(
        chatomUrl('messages.store', ['channel' => $channel->getKey()]),
        ['body' => 'too soon'],
        actingHeaders('member-1'),
    );

    $second->assertStatus(429)
        ->assertJson(['error' => 'rate_limit_exceeded'])
        ->assertHeader('Retry-After');

    expect((int) $second->headers->get('Retry-After'))->toBeGreaterThan(0)
        ->and(Message::query()->count())->toBe(1);
});

it('413s an attachment over the configured size limit', function (): void {
    config()->set('chatom.attachments.max_size', ['default' => 1024]);

    $channel = channelWithMember('member-1');

    $this->postJson(
        chatomUrl('messages.store', ['channel' => $channel->getKey()]),
        [
            'body' => 'see attachment',
            'attachments' => [[
                'type' => 'image',
                'url' => 'https://example.test/big.png',
                'size_bytes' => 2048,
            ]],
        ],
        actingHeaders('member-1'),
    )->assertStatus(413)
        ->assertJson(['error' => 'attachment_too_large']);

    expect(Message::query()->count())->toBe(0);
});

it('422s a send with neither body nor attachments (FormRequest validation)', function (): void {
    $channel = channelWithMember('member-1');

    $this->postJson(
        chatomUrl('messages.store', ['channel' => $channel->getKey()]),
        [],
        actingHeaders('member-1'),
    )->assertStatus(422)
        ->assertJsonValidationErrors(['body']);
});

// ===========================================================================
// channels
// ===========================================================================

it('creates a channel: 201 with the ChannelResource shape and the actor as Owner', function (): void {
    $response = $this->postJson(
        chatomUrl('channels.store'),
        ['type' => 'messaging', 'name' => 'General'],
        actingHeaders('owner-1'),
    );

    $response->assertCreated()
        ->assertJsonStructure(['data' => [
            'id', 'type', 'name', 'frozen', 'member_count', 'settings',
            'created_at', 'updated_at',
        ]])
        ->assertJsonPath('data.type', 'messaging')
        ->assertJsonPath('data.name', 'General');

    $channel = Channel::query()->firstOrFail();

    expect(
        ChannelMember::query()
            ->where('channel_id', $channel->getKey())
            ->where('user_id', 'owner-1')
            ->value('channel_role'),
    )->toBe(MemberRole::Owner);
});

it('indexes only the channels the actor belongs to', function (): void {
    $mine = channelWithMember('viewer', name: 'Mine');
    // A channel the actor is NOT a member of.
    channelSvc()->create(new CreateChannelData(type: 'messaging', createdBy: 'someone-else'));

    $response = $this->getJson(chatomUrl('channels.index'), actingHeaders('viewer'));

    $response->assertOk();

    $ids = collect($response->json('data'))->pluck('id')->all();

    expect($ids)->toContain((string) $mine->getKey())
        ->and($ids)->toHaveCount(1);
});

it('shows a single channel for a member: 200', function (): void {
    $channel = channelWithMember('member-1', name: 'Room');

    $this->getJson(chatomUrl('channels.show', ['channel' => $channel->getKey()]), actingHeaders('member-1'))
        ->assertOk()
        ->assertJsonPath('data.id', (string) $channel->getKey())
        ->assertJsonPath('data.name', 'Room');
});

it('403s show for a non-member', function (): void {
    $channel = channelWithMember('member-1');

    $this->getJson(chatomUrl('channels.show', ['channel' => $channel->getKey()]), actingHeaders('outsider'))
        ->assertStatus(403);
});

it('updates a channel for a privileged actor: 200', function (): void {
    // The actor is the Owner (granted update_channel) of a freshly created channel.
    $channel = channelSvc()->create(new CreateChannelData(
        type: 'messaging',
        createdBy: 'owner-1',
        name: 'Before',
    ));

    $this->patchJson(
        chatomUrl('channels.update', ['channel' => $channel->getKey()]),
        ['name' => 'After'],
        actingHeaders('owner-1'),
    )->assertOk()
        ->assertJsonPath('data.name', 'After');

    expect($channel->fresh()->name)->toBe('After');
});

it('403s a channel update for a plain member without the grant', function (): void {
    $channel = channelWithMember('member-1', role: MemberRole::Member);

    $this->patchJson(
        chatomUrl('channels.update', ['channel' => $channel->getKey()]),
        ['name' => 'Nope'],
        actingHeaders('member-1'),
    )->assertStatus(403);
});

it('soft-deletes a channel for the owner', function (): void {
    $channel = channelSvc()->create(new CreateChannelData(type: 'messaging', createdBy: 'owner-1'));
    $key = $channel->getKey();

    $this->deleteJson(chatomUrl('channels.destroy', ['channel' => $key]), [], actingHeaders('owner-1'))
        ->assertNoContent();

    expect(Channel::query()->whereKey($key)->exists())->toBeFalse()
        ->and(Channel::withTrashed()->whereKey($key)->whereNotNull('deleted_at')->exists())->toBeTrue();
});

it('adds and removes a member through the channel members routes', function (): void {
    $channel = channelSvc()->create(new CreateChannelData(type: 'messaging', createdBy: 'owner-1'));

    // Owner adds a member.
    $this->postJson(
        chatomUrl('channels.members.store', ['channel' => $channel->getKey()]),
        ['user_id' => 'joiner', 'role' => MemberRole::Member->value],
        actingHeaders('owner-1'),
    )->assertCreated()
        ->assertJsonStructure(['data' => ['channel_id', 'user_id', 'role', 'unread_count', 'joined_at']])
        ->assertJsonPath('data.user_id', 'joiner')
        ->assertJsonPath('data.role', MemberRole::Member->value);

    expect(ChannelMember::query()
        ->where('channel_id', $channel->getKey())
        ->where('user_id', 'joiner')
        ->whereNull('left_at')
        ->exists())->toBeTrue();

    // Owner removes the member (soft, left_at stamped).
    $this->deleteJson(
        chatomUrl('channels.members.destroy', ['channel' => $channel->getKey(), 'member' => 'joiner']),
        [],
        actingHeaders('owner-1'),
    )->assertNoContent();

    expect(ChannelMember::query()
        ->where('channel_id', $channel->getKey())
        ->where('user_id', 'joiner')
        ->whereNotNull('left_at')
        ->exists())->toBeTrue();
});

it('archives and unarchives a channel for the owner', function (): void {
    $channel = channelSvc()->create(new CreateChannelData(type: 'messaging', createdBy: 'owner-1'));

    $this->postJson(chatomUrl('channels.archive', ['channel' => $channel->getKey()]), [], actingHeaders('owner-1'))
        ->assertOk()
        ->assertJsonPath('data.id', (string) $channel->getKey());

    expect($channel->fresh()->archived_at)->not->toBeNull();

    $this->postJson(chatomUrl('channels.unarchive', ['channel' => $channel->getKey()]), [], actingHeaders('owner-1'))
        ->assertOk();

    expect($channel->fresh()->archived_at)->toBeNull();
});

it('422s creating a channel without a type (FormRequest validation)', function (): void {
    $this->postJson(chatomUrl('channels.store'), [], actingHeaders('owner-1'))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['type']);
});

// ===========================================================================
// reactions
// ===========================================================================

it('adds a reaction: 201 with the ReactionResource shape and refreshes the summary', function (): void {
    $channel = channelWithMember('member-1', type: 'messaging');

    $message = Message::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_id' => 'member-1',
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
        'body' => 'react to me',
    ]);

    $this->postJson(
        chatomUrl('reactions.store', ['message' => $message->getKey()]),
        ['emoji' => '👍'],
        actingHeaders('member-1'),
    )->assertCreated()
        ->assertJsonStructure(['data' => ['id', 'message_id', 'user_id', 'emoji', 'created_at']])
        ->assertJsonPath('data.emoji', '👍')
        ->assertJsonPath('data.user_id', 'member-1');

    expect($message->fresh()->reaction_summary)->toBe(['👍' => 1]);
});

it('removes a reaction (idempotent): 204', function (): void {
    $channel = channelWithMember('member-1', type: 'messaging');

    $message = Message::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_id' => 'member-1',
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
        'body' => 'react',
    ]);

    Reaction::query()->create([
        'message_id' => $message->getKey(),
        'user_id' => 'member-1',
        'emoji' => '👍',
    ]);

    $this->deleteJson(
        chatomUrl('reactions.destroy', ['message' => $message->getKey()]),
        ['emoji' => '👍'],
        actingHeaders('member-1'),
    )->assertNoContent();

    expect(Reaction::query()->where('message_id', $message->getKey())->count())->toBe(0);
});

it('403s a reaction in a type where reactions are disabled (support)', function (): void {
    // 'support' has reactions => false and members lack the add_reaction grant.
    $channel = channelWithMember('member-1', type: 'support');

    $message = Message::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_id' => 'member-1',
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
        'body' => 'no reactions here',
    ]);

    $this->postJson(
        chatomUrl('reactions.store', ['message' => $message->getKey()]),
        ['emoji' => '👍'],
        actingHeaders('member-1'),
    )->assertStatus(403)
        ->assertJson(['error' => 'reaction_not_allowed']);

    expect(Reaction::query()->count())->toBe(0);
});

it('422s a reaction with no emoji (FormRequest validation)', function (): void {
    $channel = channelWithMember('member-1', type: 'messaging');

    $message = Message::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_id' => 'member-1',
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
        'body' => 'react',
    ]);

    $this->postJson(
        chatomUrl('reactions.store', ['message' => $message->getKey()]),
        [],
        actingHeaders('member-1'),
    )->assertStatus(422)
        ->assertJsonValidationErrors(['emoji']);
});

// ===========================================================================
// read receipts
// ===========================================================================

it('marks a channel read and returns the unread count', function (): void {
    $channel = channelWithMember('reader-1', type: 'messaging');

    // A message by someone else so there is something to read.
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'user_id' => 'author-2',
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);
    Message::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_id' => 'author-2',
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
        'body' => 'hi reader',
    ]);

    $this->postJson(
        chatomUrl('reads.store', ['channel' => $channel->getKey()]),
        [],
        actingHeaders('reader-1'),
    )->assertOk()
        ->assertJsonStructure(['channel_id', 'unread_count'])
        ->assertJsonPath('channel_id', (string) $channel->getKey())
        ->assertJsonPath('unread_count', 0);
});

it('reports the unread count via the unread route', function (): void {
    $channel = channelWithMember('reader-1', type: 'messaging');

    $this->getJson(
        chatomUrl('reads.unread', ['channel' => $channel->getKey()]),
        actingHeaders('reader-1'),
    )->assertOk()
        ->assertJsonStructure(['channel_id', 'unread_count'])
        ->assertJsonPath('unread_count', 0);
});

// ===========================================================================
// typing + presence (ephemeral)
// ===========================================================================

it('starts and stops typing for a member: 204', function (): void {
    $channel = channelWithMember('typer-1', type: 'messaging');

    $this->postJson(chatomUrl('typing.start', ['channel' => $channel->getKey()]), [], actingHeaders('typer-1'))
        ->assertNoContent();

    $this->postJson(chatomUrl('typing.stop', ['channel' => $channel->getKey()]), [], actingHeaders('typer-1'))
        ->assertNoContent();
});

it('records a presence heartbeat and lists the actor online in a channel', function (): void {
    config()->set('chatom.drivers.presence', 'array');

    $channel = channelWithMember('present-1', type: 'messaging');

    $this->postJson(chatomUrl('presence.heartbeat'), [], actingHeaders('present-1'))
        ->assertNoContent();

    $response = $this->getJson(
        chatomUrl('presence.online', ['channel' => $channel->getKey()]),
        actingHeaders('present-1'),
    );

    $response->assertOk()
        ->assertJsonStructure(['channel_id', 'online']);

    expect(collect($response->json('online'))->map(fn ($id): string => (string) $id)->all())
        ->toContain('present-1');
});

// ===========================================================================
// Exception -> HTTP mapping through real endpoints
// ===========================================================================

it('404s a request against an unknown channel', function (): void {
    $this->getJson(
        chatomUrl('channels.show', ['channel' => 'does-not-exist']),
        actingHeaders('member-1'),
    )->assertStatus(404)
        ->assertJson(['error' => 'channel_not_found']);
});

it('404s a message route against an unknown message', function (): void {
    $this->postJson(
        chatomUrl('reactions.store', ['message' => 'no-such-message']),
        ['emoji' => '👍'],
        actingHeaders('member-1'),
    )->assertStatus(404)
        ->assertJson(['error' => 'message_not_found']);
});

it('403s (NotAMember) marking read in a channel the actor is not in', function (): void {
    $channel = channelWithMember('member-1', type: 'messaging');

    $this->postJson(
        chatomUrl('reads.store', ['channel' => $channel->getKey()]),
        [],
        actingHeaders('outsider'),
    )->assertStatus(403)
        ->assertJson(['error' => 'not_a_member']);
});

// ===========================================================================
// Resource shape — no internal-field leakage
// ===========================================================================

it('does not leak internal columns in the ChannelResource', function (): void {
    $channel = channelWithMember('member-1', name: 'Room');

    $payload = $this->getJson(
        chatomUrl('channels.show', ['channel' => $channel->getKey()]),
        actingHeaders('member-1'),
    )->json('data');

    expect(array_keys($payload))->toEqualCanonicalizing([
        'id', 'type', 'name', 'title', 'frozen', 'member_count', 'settings',
        'extra_data', 'last_message_at', 'archived_at', 'locked_at', 'created_at', 'updated_at',
    ]);

    // Internal columns never surface.
    expect($payload)->not->toHaveKeys(['created_by', 'panel', 'deleted_at']);
});

it('does not leak internal columns in the MessageResource', function (): void {
    $channel = channelWithMember('member-1', type: 'messaging');

    $payload = $this->postJson(
        chatomUrl('messages.store', ['channel' => $channel->getKey()]),
        ['body' => 'shape me'],
        actingHeaders('member-1'),
    )->json('data');

    // attachments[] is now a stable part of the message shape (slice 1b): the
    // relation is always loaded on the send response, so the key is present as an
    // empty list here — consistent with a history read-back — while genuine
    // internal columns (panel/deleted_at) and unloaded relations (mentions) stay out.
    expect($payload)->not->toHaveKeys(['panel', 'deleted_at', 'mentions']);
    expect($payload)->toHaveKeys(['id', 'channel_id', 'sender_id', 'type', 'status', 'body', 'attachments']);
    expect($payload['attachments'])->toBe([]);
});
