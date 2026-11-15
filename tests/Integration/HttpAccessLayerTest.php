<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Internal\Data\CreateChannelInput;
use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Data\RouteSettings;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Models\Message;
use Chatom\Reactions\Models\Reaction;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Chatom\Tests\Fixtures\Spaces\ThreadedDefaultSpace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * Drives the chatom HTTP access layer end-to-end against the real
 * registered routes (prefix app(RouteSettings::class)->prefix = api/v1/chatom) on SQLite +
 * Null drivers: the ResolveChatomUser middleware (401 on an unresolved actor),
 * the thin REST controllers, the FormRequests (422 on a missing field), the
 * Resources (shape + no internal leakage), the policies (403 on a non-member /
 * insufficient grant), and the domain-exception -> 4xx mapping (404/403/429/413).
 *
 * Acting Actor: the package owns no users table, so a test ActorProvider
 * (HeaderActorProvider) is registered through config('chatom.actors.providers'). It reads
 * the actor identifier from the X-Chatom-Actor header, so each request can act as a
 * different Actor; absence of the header yields a null actor -> a hard 401.
 */
uses(RefreshDatabase::class);

// ---------------------------------------------------------------------------
// Test actor wiring — a header-driven ActorProvider bound via config
// ---------------------------------------------------------------------------

/**
 * A minimal Actor carrying an id, kept local so the tests do not depend on
 * an internal adapter.
 */
function httpActor(string|int $id): Actor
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

/**
 * Bind a ActorProvider that resolves the acting Actor from the X-Chatom-Actor
 * request header. With no header the actor is null, exercising the middleware's
 * 401 path. Registered through config('chatom.actors.providers') exactly as a headless
 * consumer would wire its own resolver.
 */
beforeEach(function (): void {
    $resolver = new class implements ActorProvider
    {
        use ProvidesTestActorType;

        public function fromRequest(Request $request): ?Actor
        {
            $id = $request->header('X-Chatom-Actor');

            return $id === null || $id === '' ? null : httpActor($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return httpActor($id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);

    // The default broadcast driver in config is 'null' already; keep side-effect
    // pipes silent (no echo/redis in the package scaffold).
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

// ---------------------------------------------------------------------------
// Helpers — request actor header, routes, channel/member fixtures
// ---------------------------------------------------------------------------

/**
 * The JSON request headers for acting as a given actor identifier.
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
    $prefix = app(RouteSettings::class)->prefix;
    $channelsRoute = Route::getRoutes()->getByName('chatom.channels.index');
    expect($channelsRoute->uri())->toStartWith($prefix);
});

it('responds on a protected route for a resolved actor (channels index)', function (): void {
    $response = $this->getJson(chatomUrl('channels.index'), actingHeaders('4b2a1529-867b-8d69-7685-b1722ccd0149'));

    $response->assertOk()->assertJsonStructure(['data']);
});

// ===========================================================================
// middleware — unresolved actor on a protected route is a hard 401
// ===========================================================================

it('401s a protected route when no actor can be resolved', function (): void {
    // No X-Chatom-Actor header => the resolver returns null => middleware 401s.
    $this->getJson(chatomUrl('channels.index'))
        ->assertStatus(401)
        ->assertJson(['code' => 'unauthenticated']);
});

it('401s a write route too when no actor can be resolved', function (): void {
    $this->postJson(chatomUrl('channels.store'), ['type' => 'messaging'])
        ->assertStatus(401)
        ->assertJson(['code' => 'unauthenticated']);
});

// ===========================================================================
// POST messages (store)
// ===========================================================================

it('lets a member post a message: 201 with the MessageResource shape', function (): void {
    $channel = channelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    $response = $this->postJson(
        chatomUrl('messages.store', ['channel' => $channel->getKey()]),
        ['body' => '  hello  world  '],
        actingHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    );

    $response->assertCreated()
        ->assertJsonStructure(['data' => [
            'id', 'channel_id', 'sender', 'type', 'status', 'body', 'silent',
            'reply_to_id', 'parent_id', 'reaction_summary',
            'created_at', 'updated_at',
        ]])
        ->assertJsonPath('data.channel_id', (string) $channel->getKey())
        ->assertJsonPath('data.sender.id', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertJsonPath('data.type', MessageType::Regular->value)
        // The derived plaintext is verbatim (only trimmed) — inner runs of
        // whitespace are PRESERVED, no longer collapsed.
        ->assertJsonPath('data.body', 'hello  world');

    expect(Message::query()->count())->toBe(1);
});

it('accepts a structured message-document and returns it on the MessageResource', function (): void {
    $channel = channelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');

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
                ['type' => 'mention', 'attrs' => ['actorType' => 'user', 'actorId' => '9f9d51bc-70ef-21ca-5c14-f307980a29d8', 'label' => '@Bob']],
            ]],
        ],
    ];

    $response = $this->postJson(
        chatomUrl('messages.store', ['channel' => $channel->getKey()]),
        ['content' => $content],
        actingHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    );

    $response->assertCreated()
        ->assertJsonPath('data.content.type', 'doc')
        ->assertJsonPath('data.content.schemaVersion', 1)
        // server-derived plaintext projection, blocks joined with a blank line
        ->assertJsonPath('data.body', "hello there\n\n@Bob");

    $stored = Message::query()->firstOrFail();
    expect($stored->content['content'])->toBeSameJson($content['content']);
});

it('422s a message-document that fails the write-boundary node allowlist', function (): void {
    $channel = channelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');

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
        actingHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertStatus(422)
        // The HTTP error code is the class-basename mapping (message_rejected); the
        // precise content_invalid:* detail is now surfaced as a distinct `reason`
        // field so a client can branch on the specific cause.
        ->assertJson(['code' => 'message_rejected'])
        ->assertJsonPath('reason', 'content_invalid:link_protocol_not_allowed:javascript');

    expect(Message::query()->count())->toBe(0);
});

it('threads a reply onto a message of the same channel', function (): void {
    ChatomConfig::set('chatom.default_space', ThreadedDefaultSpace::class);
    $actor = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $channel = channelWithMember($actor, 'team');
    $headers = actingHeaders($actor);
    $url = chatomUrl('messages.store', ['channel' => $channel->getKey()]);
    $root = $this->postJson($url, ['body' => 'root'], $headers)->assertCreated()->json('data.id');

    $this->postJson($url, ['body' => 'reply', 'reply_to_id' => $root, 'parent_id' => $root], $headers)
        ->assertCreated()
        ->assertJsonPath('data.reply_to_id', $root)
        ->assertJsonPath('data.parent_id', $root);
});

it('422s a parent with threads_disabled when the channel type has no threads', function (): void {
    ChatomConfig::set('chatom.default_space', ThreadedDefaultSpace::class);
    $actor = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $channel = channelWithMember($actor);
    $headers = actingHeaders($actor);
    $url = chatomUrl('messages.store', ['channel' => $channel->getKey()]);
    $root = $this->postJson($url, ['body' => 'root'], $headers)->assertCreated()->json('data.id');

    $this->postJson($url, ['body' => 'reply', 'parent_id' => $root], $headers)
        ->assertStatus(422)
        ->assertJson(['code' => 'message_rejected'])
        ->assertJsonPath('reason', 'threads_disabled');

    expect(Message::query()->count())->toBe(1);
});

it('422s a reply or parent that is not a message of the channel', function (string $field, string $reason, string $target): void {
    ChatomConfig::set('chatom.default_space', ThreadedDefaultSpace::class);
    $actor = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $channel = channelWithMember($actor, 'team');
    $other = channelWithMember($actor, 'team');
    $headers = actingHeaders($actor);
    $foreign = $this->postJson(chatomUrl('messages.store', ['channel' => $other->getKey()]), ['body' => 'elsewhere'], $headers)
        ->assertCreated()->json('data.id');
    $id = match ($target) {
        'foreign' => $foreign,
        'missing' => '0192f3a4-5b6c-7d8e-9f01-23456789abcd',
        default => 'not-a-key',
    };

    $this->postJson(chatomUrl('messages.store', ['channel' => $channel->getKey()]), ['body' => 'reply', $field => $id], $headers)
        ->assertStatus(422)
        ->assertJson(['code' => 'message_rejected'])
        ->assertJsonPath('reason', $reason);

    expect(Message::query()->where('channel_id', $channel->getKey())->count())->toBe(0);
})->with([
    'reply into another channel' => ['reply_to_id', 'reply_to_invalid', 'foreign'],
    'reply to a missing message' => ['reply_to_id', 'reply_to_invalid', 'missing'],
    'reply to a malformed id' => ['reply_to_id', 'reply_to_invalid', 'malformed'],
    'parent in another channel' => ['parent_id', 'parent_invalid', 'foreign'],
    'parent missing' => ['parent_id', 'parent_invalid', 'missing'],
    'parent malformed' => ['parent_id', 'parent_invalid', 'malformed'],
]);

it('404s a non-member posting to a private channel, like a missing one', function (): void {
    $channel = channelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    $this->postJson(
        chatomUrl('messages.store', ['channel' => $channel->getKey()]),
        ['body' => 'let me in'],
        actingHeaders('bed945e0-718a-8762-91b2-2dd13f70586a'),
    )->assertStatus(404)->assertJson(['code' => 'channel_not_found']);

    expect(Message::query()->count())->toBe(0);
});

it('429s a too-soon second send under slow mode, with a Retry-After header', function (): void {
    // 'support' ships slow_mode_seconds = 5 and grants member send_message.
    $channel = channelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148', type: 'support');

    $first = $this->postJson(
        chatomUrl('messages.store', ['channel' => $channel->getKey()]),
        ['body' => 'first'],
        actingHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    );
    $first->assertCreated();

    $second = $this->postJson(
        chatomUrl('messages.store', ['channel' => $channel->getKey()]),
        ['body' => 'too soon'],
        actingHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    );

    $second->assertStatus(429)
        ->assertJson(['code' => 'rate_limit_exceeded'])
        ->assertHeader('Retry-After');

    expect((int) $second->headers->get('Retry-After'))->toBeGreaterThan(0)
        ->and(Message::query()->count())->toBe(1);
});

it('413s an attachment over the configured size limit', function (): void {
    ChatomConfig::set('chatom-attachments.max_size', ['default' => 1024]);

    $channel = channelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');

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
        actingHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertStatus(413)
        ->assertJson(['code' => 'attachments.too_large']);

    expect(Message::query()->count())->toBe(0);
});

it('422s a send with neither body nor attachments (FormRequest validation)', function (): void {
    $channel = channelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    $this->postJson(
        chatomUrl('messages.store', ['channel' => $channel->getKey()]),
        [],
        actingHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertStatus(422)
        ->assertJsonFragment(['pointer' => '#/body']);
});

// ===========================================================================
// channels
// ===========================================================================

it('creates a channel: 201 with the ChannelResource shape and the actor as Owner', function (): void {
    $response = $this->postJson(
        chatomUrl('channels.store'),
        ['type' => 'messaging', 'name' => 'General'],
        actingHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'),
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
            ->where('actor_id', '25f2b827-1f7f-fa7e-5a33-96421f54155f')
            ->value('channel_role'),
    )->toBe(MemberRole::Owner);
});

it('indexes only the channels the actor belongs to', function (): void {
    $mine = channelWithMember('4b2a1529-867b-8d69-7685-b1722ccd0149', name: 'Mine');
    // A channel the actor is NOT a member of.
    channelSvc()->create(new CreateChannelInput(type: 'messaging', createdBy: ActorRef::of('user', '2bb75db2-8b66-54f8-3fa4-be70f6dc6bfc')));

    $response = $this->getJson(chatomUrl('channels.index'), actingHeaders('4b2a1529-867b-8d69-7685-b1722ccd0149'));

    $response->assertOk();

    $ids = collect($response->json('data'))->pluck('id')->all();

    expect($ids)->toContain((string) $mine->getKey())
        ->and($ids)->toHaveCount(1);
});

it('shows a single channel for a member: 200', function (): void {
    $channel = channelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148', name: 'channel');

    $this->getJson(chatomUrl('channels.show', ['channel' => $channel->getKey()]), actingHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'))
        ->assertOk()
        ->assertJsonPath('data.id', (string) $channel->getKey())
        ->assertJsonPath('data.name', 'channel');
});

it('404s show for a non-member, like a missing channel', function (): void {
    $channel = channelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    $this->getJson(chatomUrl('channels.show', ['channel' => $channel->getKey()]), actingHeaders('bed945e0-718a-8762-91b2-2dd13f70586a'))
        ->assertStatus(404)->assertJson(['code' => 'channel_not_found']);
});

it('updates a channel for a privileged actor: 200', function (): void {
    // The actor is the Owner (granted update_channel) of a freshly created channel.
    $channel = channelSvc()->create(new CreateChannelInput(
        type: 'messaging',
        createdBy: ActorRef::of('user', '25f2b827-1f7f-fa7e-5a33-96421f54155f'),
        name: 'Before',
    ));

    $this->patchJson(
        chatomUrl('channels.update', ['channel' => $channel->getKey()]),
        ['name' => 'After', 'revision' => (int) $channel->fresh()->revision],
        actingHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'),
    )->assertOk()
        ->assertJsonPath('data.name', 'After');

    expect($channel->fresh()->name)->toBe('After');
});

it('requires a channel revision and rejects a stale channel update', function (): void {
    $actor = '25f2b827-1f7f-fa7e-5a33-96421f54155f';
    $channel = channelSvc()->create(new CreateChannelInput(type: 'messaging', createdBy: ActorRef::of('user', $actor), name: 'Before'));
    $url = chatomUrl('channels.update', ['channel' => $channel->getKey()]);

    $this->patchJson($url, ['name' => 'No revision'], actingHeaders($actor))
        ->assertStatus(422)->assertJsonFragment(['pointer' => '#/revision']);
    $this->patchJson($url, ['name' => 'Stale', 'revision' => 2], actingHeaders($actor))
        ->assertStatus(412)->assertJsonPath('code', 'stale_revision');

    expect($channel->fresh()->name)->toBe('Before');
});

it('403s a channel update for a plain member without the grant', function (): void {
    $channel = channelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148', role: MemberRole::Member);

    $this->patchJson(
        chatomUrl('channels.update', ['channel' => $channel->getKey()]),
        ['name' => 'Nope', 'revision' => (int) $channel->fresh()->revision],
        actingHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertStatus(403);
});

it('soft-deletes a channel for the owner', function (): void {
    $channel = channelSvc()->create(new CreateChannelInput(type: 'messaging', createdBy: ActorRef::of('user', '25f2b827-1f7f-fa7e-5a33-96421f54155f')));
    $key = $channel->getKey();

    $this->deleteJson(chatomUrl('channels.destroy', ['channel' => $key]), ['revision' => (int) $channel->fresh()->revision], actingHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))
        ->assertNoContent();

    expect(Channel::query()->whereKey($key)->exists())->toBeFalse()
        ->and(Channel::withTrashed()->whereKey($key)->whereNotNull('deleted_at')->exists())->toBeTrue();
});

it('adds and removes a member through the channel members routes', function (): void {
    $channel = channelSvc()->create(new CreateChannelInput(type: 'messaging', createdBy: ActorRef::of('user', '25f2b827-1f7f-fa7e-5a33-96421f54155f')));

    // Owner adds a member.
    $this->postJson(
        chatomUrl('channels.members.store', ['channel' => $channel->getKey()]),
        ['user_id' => 'b856b4dc-fe88-cedf-7f61-6034d4485c33', 'role' => MemberRole::Member->value],
        actingHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'),
    )->assertCreated()
        ->assertJsonStructure(['data' => ['channel_id', 'member', 'role', 'joined_at']])
        ->assertJsonPath('data.member.id', 'b856b4dc-fe88-cedf-7f61-6034d4485c33')
        ->assertJsonPath('data.role', MemberRole::Member->value);

    expect(ChannelMember::query()
        ->where('channel_id', $channel->getKey())
        ->where('actor_id', 'b856b4dc-fe88-cedf-7f61-6034d4485c33')
        ->whereNull('left_at')
        ->exists())->toBeTrue();

    // Owner removes the member (soft, left_at stamped).
    $this->deleteJson(
        chatomUrl('channels.members.destroy', ['channel' => $channel->getKey(), 'member' => 'b856b4dc-fe88-cedf-7f61-6034d4485c33']),
        [],
        actingHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'),
    )->assertNoContent();

    expect(ChannelMember::query()
        ->where('channel_id', $channel->getKey())
        ->where('actor_id', 'b856b4dc-fe88-cedf-7f61-6034d4485c33')
        ->whereNotNull('left_at')
        ->exists())->toBeTrue();
});

it('archives and unarchives a channel for the owner', function (): void {
    $channel = channelSvc()->create(new CreateChannelInput(type: 'messaging', createdBy: ActorRef::of('user', '25f2b827-1f7f-fa7e-5a33-96421f54155f')));

    $this->postJson(chatomUrl('channels.archive', ['channel' => $channel->getKey()]), ['revision' => (int) $channel->fresh()->revision], actingHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))
        ->assertOk()
        ->assertJsonPath('data.id', (string) $channel->getKey());

    expect($channel->fresh()->archived_at)->not->toBeNull();

    $this->postJson(chatomUrl('channels.unarchive', ['channel' => $channel->getKey()]), ['revision' => (int) $channel->fresh()->revision], actingHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))
        ->assertOk();

    expect($channel->fresh()->archived_at)->toBeNull();
});

it('422s creating a channel without a type (FormRequest validation)', function (): void {
    $this->postJson(chatomUrl('channels.store'), [], actingHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))
        ->assertStatus(422)
        ->assertJsonFragment(['pointer' => '#/type']);
});

// ===========================================================================
// reactions
// ===========================================================================

it('adds a reaction: 201 with the ReactionResource shape and refreshes the summary', function (): void {
    $channel = channelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148', type: 'messaging');

    $message = Message::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_type' => 'user', 'sender_id' => '717982dd-6ff5-72fd-8e4c-2d9ceb205148',
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
        'body' => 'react to me',
    ]);

    $this->postJson(
        chatomUrl('reactions.store', ['message' => $message->getKey()]),
        ['emoji' => '👍'],
        actingHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertCreated()
        ->assertJsonStructure(['data' => ['id', 'message_id', 'reactor', 'emoji', 'created_at']])
        ->assertJsonPath('data.emoji', '👍')
        ->assertJsonPath('data.reactor.id', '717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    expect($message->fresh()->reaction_summary)->toBe(['👍' => 1]);
});

it('removes a reaction (idempotent): 204', function (): void {
    $channel = channelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148', type: 'messaging');

    $message = Message::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_type' => 'user', 'sender_id' => '717982dd-6ff5-72fd-8e4c-2d9ceb205148',
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
        'body' => 'react',
    ]);

    Reaction::query()->create([
        'message_id' => $message->getKey(),
        'actor_type' => 'user', 'actor_id' => '717982dd-6ff5-72fd-8e4c-2d9ceb205148',
        'emoji' => '👍',
    ]);

    $this->deleteJson(
        chatomUrl('reactions.destroy', ['message' => $message->getKey()]),
        ['emoji' => '👍'],
        actingHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertNoContent();

    expect(Reaction::query()->where('message_id', $message->getKey())->count())->toBe(0);
});

it('403s a reaction in a type where reactions are disabled (support)', function (): void {
    // 'support' has reactions => false and members lack the add_reaction grant.
    $channel = channelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148', type: 'support');

    $message = Message::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_type' => 'user', 'sender_id' => '717982dd-6ff5-72fd-8e4c-2d9ceb205148',
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
        'body' => 'no reactions here',
    ]);

    $this->postJson(
        chatomUrl('reactions.store', ['message' => $message->getKey()]),
        ['emoji' => '👍'],
        actingHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertStatus(403)
        ->assertJson(['code' => 'reaction_not_allowed']);

    expect(Reaction::query()->count())->toBe(0);
});

it('422s a reaction with no emoji (FormRequest validation)', function (): void {
    $channel = channelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148', type: 'messaging');

    $message = Message::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_type' => 'user', 'sender_id' => '717982dd-6ff5-72fd-8e4c-2d9ceb205148',
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
        'body' => 'react',
    ]);

    $this->postJson(
        chatomUrl('reactions.store', ['message' => $message->getKey()]),
        [],
        actingHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertStatus(422)
        ->assertJsonFragment(['pointer' => '#/emoji']);
});

// ===========================================================================
// read receipts
// ===========================================================================

it('marks a channel read and returns the unread count', function (): void {
    $channel = channelWithMember('ba5041c3-9574-45fa-ac88-261a76de4983', type: 'messaging');

    // A message by someone else so there is something to read.
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => '17aafa3d-4b44-4fe7-bd99-8a8350729460',
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);
    Message::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_type' => 'user', 'sender_id' => '17aafa3d-4b44-4fe7-bd99-8a8350729460',
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
        'body' => 'hi reader',
    ]);

    $this->postJson(
        chatomUrl('reads.store', ['channel' => $channel->getKey()]),
        [],
        actingHeaders('ba5041c3-9574-45fa-ac88-261a76de4983'),
    )->assertOk()
        ->assertJsonStructure(['channel_id', 'unread_count'])
        ->assertJsonPath('channel_id', (string) $channel->getKey())
        ->assertJsonPath('unread_count', 0);
});

it('reports the unread count via the unread route', function (): void {
    $channel = channelWithMember('ba5041c3-9574-45fa-ac88-261a76de4983', type: 'messaging');

    $this->getJson(
        chatomUrl('reads.unread', ['channel' => $channel->getKey()]),
        actingHeaders('ba5041c3-9574-45fa-ac88-261a76de4983'),
    )->assertOk()
        ->assertJsonStructure(['channel_id', 'unread_count'])
        ->assertJsonPath('unread_count', 0);
});

// ===========================================================================
// typing + presence (ephemeral)
// ===========================================================================

it('starts and stops typing for a member: 204', function (): void {
    $channel = channelWithMember('e8d65fbe-154b-fa99-765f-4f4b9f0f9b10', type: 'messaging');

    $this->postJson(chatomUrl('typing.start', ['channel' => $channel->getKey()]), [], actingHeaders('e8d65fbe-154b-fa99-765f-4f4b9f0f9b10'))
        ->assertNoContent();

    $this->postJson(chatomUrl('typing.stop', ['channel' => $channel->getKey()]), [], actingHeaders('e8d65fbe-154b-fa99-765f-4f4b9f0f9b10'))
        ->assertNoContent();
});

it('records a presence heartbeat and lists the actor online in a channel', function (): void {
    ChatomConfig::set('chatom.drivers.presence', 'array');

    $channel = channelWithMember('6a337c18-b9c3-909c-7cdb-9ef3714c2344', type: 'messaging');

    $this->postJson(chatomUrl('presence.heartbeat'), [], actingHeaders('6a337c18-b9c3-909c-7cdb-9ef3714c2344'))
        ->assertNoContent();

    $response = $this->getJson(
        chatomUrl('presence.online', ['channel' => $channel->getKey()]),
        actingHeaders('6a337c18-b9c3-909c-7cdb-9ef3714c2344'),
    );

    $response->assertOk()
        ->assertJsonStructure(['channel_id', 'online']);

    expect(collect($response->json('online'))->map(fn ($actor): string => $actor['id'])->all())
        ->toContain('6a337c18-b9c3-909c-7cdb-9ef3714c2344');
});

// ===========================================================================
// Exception -> HTTP mapping through real endpoints
// ===========================================================================

it('404s a request against an unknown channel', function (): void {
    $this->getJson(
        chatomUrl('channels.show', ['channel' => 'b6957d04-6266-83da-3854-974e02e35fdd']),
        actingHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertStatus(404)
        ->assertJson(['code' => 'channel_not_found']);
});

it('404s a message route against an unknown message', function (): void {
    $this->postJson(
        chatomUrl('reactions.store', ['message' => '478a8386-de95-2e6b-726d-6b893744e983']),
        ['emoji' => '👍'],
        actingHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertStatus(404)
        ->assertJson(['code' => 'message_not_found']);
});

it('404s marking read in a private channel the actor is not in', function (): void {
    $channel = channelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148', type: 'messaging');

    $this->postJson(
        chatomUrl('reads.store', ['channel' => $channel->getKey()]),
        [],
        actingHeaders('bed945e0-718a-8762-91b2-2dd13f70586a'),
    )->assertStatus(404)
        ->assertJson(['code' => 'channel_not_found']);
});

// ===========================================================================
// Resource shape — no internal-field leakage
// ===========================================================================

it('does not leak internal columns in the ChannelResource', function (): void {
    $channel = channelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148', name: 'channel');

    $payload = $this->getJson(
        chatomUrl('channels.show', ['channel' => $channel->getKey()]),
        actingHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->json('data');

    expect(array_keys($payload))->toEqualCanonicalizing([
        'id', 'type', 'name', 'title', 'frozen', 'revision', 'member_count', 'settings',
        'extra_data', 'last_message_at', 'archived_at', 'locked_at', 'created_at', 'updated_at',
    ]);

    // Internal columns never surface.
    expect($payload)->not->toHaveKeys(['created_by', 'space', 'deleted_at']);
});

it('does not leak internal columns in the MessageResource', function (): void {
    $channel = channelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148', type: 'messaging');

    $payload = $this->postJson(
        chatomUrl('messages.store', ['channel' => $channel->getKey()]),
        ['body' => 'shape me'],
        actingHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->json('data');

    // attachments[] is now a stable part of the message shape: the
    // relation is always loaded on the send response, so the key is present as an
    // empty list here — consistent with a history read-back — while genuine
    // internal columns (space/deleted_at) and unloaded relations (mentions) stay out.
    expect($payload)->not->toHaveKeys(['space', 'deleted_at', 'mentions']);
    expect($payload)->toHaveKeys(['id', 'channel_id', 'sender', 'type', 'status', 'body', 'attachments']);
    expect($payload['attachments'])->toBe([]);
});
