<?php

declare(strict_types=1);

use Chatom\ChatManager;
use Chatom\Content\ChatomDocument;
use Chatom\Contracts\Chatable;
use Chatom\Contracts\Drivers\BroadcastDriver;
use Chatom\Contracts\UserResolver;
use Chatom\Data\Messages\EditMessageData;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Enums\Members\MemberRole;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Members\ChannelMember;
use Chatom\Models\Messages\Message;
use Chatom\Services\Messages\MessageService;
use Chatom\Support\ChannelTypeDefinition;
use Chatom\Support\ChannelTypeRegistry;
use Chatom\Tests\Fixtures\Extensions\CounterExtension;
use Chatom\Tests\Fixtures\Extensions\CounterExtensionFixture;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;

/**
 * Pins the THREE Slice 6a review fixes (commit 2e44f37) as named, explicit cases —
 * complementing ExtensionActionRoundTripTest (which proves the happy round-trip) with
 * the regression guards the review demanded:
 *
 *   FIX 1 — AUTHORIZE BEFORE instance resolution. A non-member, an ungranted member
 *           and a muted member ALL get a uniform 403 (action_not_allowed) regardless
 *           of whether the targeted instance is unknown, render-only or a real
 *           interactive instance — so existence/interactivity never leaks to someone
 *           who may not interact. A granted member still sees the normal
 *           404-unknown / 422-render-only / 200-real behaviour.
 *
 *   FIX 2 — ATOMIC idempotency + EXPLICIT store. A replayed idempotency key never
 *           double-applies (state advances once, ExtensionUpdated fires once); a fresh
 *           key advances again; the guard resolves the store from
 *           chatom.idempotency.store and warns once when it is a non-shared (array) one.
 *
 *   FIX 3 — EDIT PRESERVES accumulated child state. A counter advanced to a non-initial
 *           state via real actions keeps its accumulated `data` when the message is
 *           later edited (body-only) while the document still carries the node's
 *           ORIGINAL snapshot — the edit must not zero votes. Adding a brand-new
 *           instance still seeds its row; removing a node still deletes its row.
 *
 * Mirrors ExtensionActionRoundTripTest's harness: header-driven UserResolver
 * (X-Chatom-Actor), a spy BroadcastDriver registered as 'spy', and
 * CounterExtensionFixture::install()/uninstall() owning the child table outside the
 * RefreshDatabase-managed default-panel schema. Helper names are prefixed `fix*` to
 * avoid colliding with the round-trip file's top-level helpers (Pest loads both into
 * one process).
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('chatom.drivers.broadcast', 'spy');

    $resolver = new class implements UserResolver
    {
        public function resolveFromRequest(Request $request): ?Chatable
        {
            $id = $request->header('X-Chatom-Actor');

            return $id === null || $id === '' ? null : fixActor($id);
        }

        public function resolveById(string|int $id): ?Chatable
        {
            return fixActor($id);
        }
    };

    config()->set('chatom.user.resolver', $resolver::class);
    app()->instance($resolver::class, $resolver);

    $this->spy = fixBroadcastSpy();

    CounterExtensionFixture::install();
});

afterEach(function (): void {
    CounterExtensionFixture::uninstall();
});

// ---------------------------------------------------------------------------
// Harness — Chatable stub, channel/member helpers, counter send, spy driver
// ---------------------------------------------------------------------------

function fixActor(string|int $id = '717982dd-6ff5-72fd-8e4c-2d9ceb205148'): Chatable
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
            return 'Member '.$this->id;
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

/**
 * A persisted channel plus an active Member membership for each given user id (the
 * messaging preset grants Member the InteractWithExtension action).
 *
 * @param  array<int, string>  $memberIds
 */
function fixChannel(array $memberIds = ['717982dd-6ff5-72fd-8e4c-2d9ceb205148'], string $type = 'messaging'): Channel
{
    $channel = Channel::query()->create([
        'type' => $type,
        'created_by' => 'ee243325-9b0f-e399-b40e-81d2c98a38b6',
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

function fixService(): MessageService
{
    return app(MessageService::class);
}

/**
 * Send a message carrying a single counter `extension` node and return it.
 *
 * @param  array<string, mixed>  $data
 */
function fixSendCounter(Channel $channel, Chatable $sender, string $instanceId = 'cnt-1', array $data = ['label' => 'Votes', 'count' => 0]): Message
{
    return fixService()->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: ChatomDocument::fromArray([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'extension',
                    'attrs' => [
                        'ext' => CounterExtensionFixture::SLUG,
                        'instanceId' => $instanceId,
                        'version' => 1,
                        'fallbackText' => '[counter]',
                        'data' => $data,
                    ],
                ],
            ],
        ]),
    ));
}

/**
 * Send a message carrying a single render-only chatom.link-card node and return it.
 */
function fixSendLinkCard(Channel $channel, Chatable $sender, string $instanceId = 'lc-1'): Message
{
    return fixService()->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: ChatomDocument::fromArray([
            'type' => 'doc',
            'content' => [
                ['type' => 'extension', 'attrs' => [
                    'ext' => 'chatom.link-card',
                    'instanceId' => $instanceId,
                    'version' => 1,
                    'fallbackText' => '[card] chatom.dev',
                    'data' => ['url' => 'https://chatom.dev', 'title' => 'Chatom'],
                ]],
            ],
        ]),
    ));
}

/**
 * A spy BroadcastDriver registered as 'spy', recording every toChannel() call
 * (event + payload) for assertion.
 */
function fixBroadcastSpy(): stdClass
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
 * Every recorded spy call carrying the given broadcast event name.
 *
 * @return array<int, array{channelId: string, event: string, payload: array<string, mixed>}>
 */
function fixCallsFor(stdClass $spy, string $event): array
{
    return array_values(array_filter(
        $spy->channelCalls,
        static fn (array $call): bool => $call['event'] === $event,
    ));
}

/**
 * POST an action to the extension endpoint as the given actor.
 *
 * @param  array<string, mixed>  $body
 */
function fixPost(Message $message, string $instanceId, array $body, string $actor): TestResponse
{
    return test()->postJson(
        route('chatom.extensions.actions', ['message' => $message->getKey(), 'instance' => $instanceId]),
        $body,
        ['X-Chatom-Actor' => $actor],
    );
}

/**
 * Register a `no-interact` channel type identical to messaging but whose Member role
 * is granted NOTHING (canInteract is false for a member) — proves the grant gate is
 * distinct from membership.
 */
function fixUngrantedChannelType(): void
{
    $registry = ChannelTypeRegistry::fromConfig(config('chatom.channel_types', []));
    $registry->register(
        type: 'no-interact',
        definition: (new ChannelTypeDefinition)->with(grants: [
            MemberRole::Member->value => [],
        ]),
    );
    app()->instance(ChannelTypeRegistry::class, $registry);
}

// ===========================================================================
// FIX 1 — authorize BEFORE instance resolution → UNIFORM 403, no info leak
//
// A non-member must NOT be able to distinguish instance state from the response:
// whether the instanceId is unknown, render-only, or a real interactive instance,
// they get the SAME 403 (action_not_allowed) — never 404/422 (which would reveal
// existence / interactivity). The same uniform 403 holds for a member WITHOUT the
// grant and for a muted member.
// ===========================================================================

it('returns a uniform 403 for a NON-MEMBER regardless of the instance state', function (string $variant, string $targetInstanceId): void {
    // '72122ce9-6bfe-c66e-2396-d2e25225d70a' is the only member; 'bed945e0-718a-8762-91b2-2dd13f70586a' never joined the channel.
    $sender = fixActor('72122ce9-6bfe-c66e-2396-d2e25225d70a');
    $channel = fixChannel(['72122ce9-6bfe-c66e-2396-d2e25225d70a']);

    // The message the non-member POSTs against: a real counter, or (for the
    // render-only case) a chatom.link-card message.
    $message = $variant === 'link-card'
        ? fixSendLinkCard($channel, $sender)
        : fixSendCounter($channel, $sender);

    $spy = fixBroadcastSpy();

    // Whatever the targeted instance is (unknown / render-only / real interactive),
    // a non-member sees the SAME 403 with the SAME error code — existence and
    // interactivity are NOT leaked. A member would see 404 / 422 / 200 respectively.
    fixPost($message, $targetInstanceId, ['action_id' => 'increment', 'idempotency_key' => 'k1'], 'bed945e0-718a-8762-91b2-2dd13f70586a')
        ->assertForbidden()
        ->assertJsonPath('error', 'action_not_allowed');

    // Nothing was broadcast.
    expect(fixCallsFor($spy, 'extension.updated'))->toBe([]);
})->with([
    // (a) unknown instanceId — the message carries a real counter, but the actor
    //     targets an instanceId that does not exist. A member would get 404.
    'unknown instanceId' => ['real', 'b6957d04-6266-83da-3854-974e02e35fdd'],
    // (b) a RENDER-ONLY instance (chatom.link-card). A member would get 422.
    'render-only instance' => ['link-card', 'lc-1'],
    // (c) a REAL interactive instance (test.counter). A member would get 200.
    'real interactive instance' => ['real', 'cnt-1'],
]);

it('returns a uniform 403 for a MEMBER WITHOUT the interact grant on a real instance', function (): void {
    $sender = fixActor('72122ce9-6bfe-c66e-2396-d2e25225d70a');
    $channel = fixChannel(['72122ce9-6bfe-c66e-2396-d2e25225d70a']);
    $message = fixSendCounter($channel, $sender);

    // '95cf9869-b2e0-edff-f0ba-fb4ffea27a70' joins a no-interact type that grants Member nothing.
    fixUngrantedChannelType();
    $channel->forceFill(['type' => 'no-interact'])->save();
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'user_id' => '95cf9869-b2e0-edff-f0ba-fb4ffea27a70',
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    $spy = fixBroadcastSpy();

    fixPost($message, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => 'k1'], '95cf9869-b2e0-edff-f0ba-fb4ffea27a70')
        ->assertForbidden()
        ->assertJsonPath('error', 'action_not_allowed');

    expect(CounterExtension::query()->where('instance_id', 'cnt-1')->firstOrFail()->getAttribute('data'))
        ->toBe(['label' => 'Votes', 'count' => 0])
        ->and(fixCallsFor($spy, 'extension.updated'))->toBe([]);
});

it('returns a uniform 403 for a MUTED member on a real instance', function (): void {
    $sender = fixActor('72122ce9-6bfe-c66e-2396-d2e25225d70a');
    $channel = fixChannel(['72122ce9-6bfe-c66e-2396-d2e25225d70a']);
    $message = fixSendCounter($channel, $sender);

    // 'fc9314d4-d3b1-08a4-012b-70b19f965d6a' holds the grant but is muted into the future.
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'user_id' => 'fc9314d4-d3b1-08a4-012b-70b19f965d6a',
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
        'muted_until' => now()->addHour(),
    ]);

    $spy = fixBroadcastSpy();

    fixPost($message, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => 'k1'], 'fc9314d4-d3b1-08a4-012b-70b19f965d6a')
        ->assertForbidden()
        ->assertJsonPath('error', 'action_not_allowed');

    expect(CounterExtension::query()->where('instance_id', 'cnt-1')->firstOrFail()->getAttribute('data'))
        ->toBe(['label' => 'Votes', 'count' => 0])
        ->and(fixCallsFor($spy, 'extension.updated'))->toBe([]);
});

it('still gives a GRANTED member the normal 404 / 422 / 200 (existence is not hidden from them)', function (): void {
    $sender = fixActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = fixChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
    $counter = fixSendCounter($channel, $sender);

    // unknown instanceId -> 404 (a member is allowed to learn it does not exist)
    fixPost($counter, 'nope', ['action_id' => 'increment', 'idempotency_key' => 'k1'], '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertNotFound()
        ->assertJsonPath('error', 'extension_instance_not_found');

    // render-only instance -> 422 (a member learns it is not interactive)
    $card = fixSendLinkCard($channel, $sender, instanceId: 'lc-1');
    fixPost($card, 'lc-1', ['action_id' => 'press', 'idempotency_key' => 'k1'], '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertStatus(422)
        ->assertJsonPath('error', 'extension_not_interactive');

    // real interactive instance -> 200
    fixPost($counter, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => 'k1'], '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertOk()
        ->assertJsonPath('data.count', 1);
});

// ===========================================================================
// FIX 2 — atomic idempotency + explicit store
// ===========================================================================

it('does not double-apply a replayed idempotency key and fires ExtensionUpdated only once', function (): void {
    $sender = fixActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = fixChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148', 'dc8f4435-2c64-e562-95f3-3e636b555252']);
    $message = fixSendCounter($channel, $sender);

    $spy = fixBroadcastSpy();

    // First apply with key k1: a real transition.
    fixPost($message, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => 'k1'], '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertOk()
        ->assertJsonPath('data.count', 1);

    // SAME key replayed: short-circuits to the current AGGREGATE (count + voters),
    // never re-runs the handler, fires no second event.
    $replay = fixPost($message, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => 'k1'], '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertOk()
        ->assertJsonPath('data.count', 1);

    // The short-circuit returns the child-row aggregate (`voters`), not the
    // per-viewer projection (`voted`).
    expect($replay->json('data'))->toBe(['label' => 'Votes', 'count' => 1, 'voters' => ['717982dd-6ff5-72fd-8e4c-2d9ceb205148']]);

    expect(CounterExtension::query()->where('instance_id', 'cnt-1')->firstOrFail()->getAttribute('data')['count'])->toBe(1)
        ->and(fixCallsFor($spy, 'extension.updated'))->toHaveCount(1);

    // A DIFFERENT key from a DIFFERENT actor advances again: count 2, second event.
    fixPost($message, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => 'k2'], 'dc8f4435-2c64-e562-95f3-3e636b555252')
        ->assertOk()
        ->assertJsonPath('data.count', 2)
        ->assertJsonPath('data.voted', true);

    expect(CounterExtension::query()->where('instance_id', 'cnt-1')->firstOrFail()->getAttribute('data')['count'])->toBe(2)
        ->and(fixCallsFor($spy, 'extension.updated'))->toHaveCount(2);
});

it('resolves the idempotency store from the configured store name (named array store)', function (): void {
    // Point the guard at an EXPLICIT named cache store; the dedup must still hold.
    config()->set('cache.stores.chatom_idem', ['driver' => 'array', 'serialize' => false]);
    config()->set('chatom.idempotency.store', 'chatom_idem');

    $sender = fixActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = fixChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
    $message = fixSendCounter($channel, $sender);

    $spy = fixBroadcastSpy();

    fixPost($message, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => 'cfg-k1'], '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertOk()
        ->assertJsonPath('data.count', 1);

    // Same key against the SAME configured store short-circuits — proof the claim
    // landed in the configured store, not some unrelated default.
    fixPost($message, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => 'cfg-k1'], '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertOk();

    expect(CounterExtension::query()->where('instance_id', 'cnt-1')->firstOrFail()->getAttribute('data')['count'])->toBe(1)
        ->and(fixCallsFor($spy, 'extension.updated'))->toHaveCount(1);
});

it('warns once when the configured idempotency store is a non-shared (array) driver', function (): void {
    // The warn-once guard keys on the RESOLVED store NAME via a per-process static,
    // so other tests resolving the default store would race this assertion. Point at
    // a freshly-named array store NO other test resolves — its warn-once window is
    // guaranteed pristine for this run.
    $store = 'chatom_idem_warn_'.uniqid();
    config()->set("cache.stores.{$store}", ['driver' => 'array', 'serialize' => false]);
    config()->set('chatom.idempotency.store', $store);

    Log::spy();

    $sender = fixActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = fixChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148', 'dc8f4435-2c64-e562-95f3-3e636b555252']);
    $message = fixSendCounter($channel, $sender);

    // Two distinct claims against the same non-shared store: the warning must fire
    // exactly ONCE (once per resolved store name), never per request.
    fixPost($message, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => 'warn-k1'], '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertOk();
    fixPost($message, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => 'warn-k2'], 'dc8f4435-2c64-e562-95f3-3e636b555252')
        ->assertOk();

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message): bool => str_contains($message, 'non-shared cache store')
            && str_contains($message, $store))
        ->once();
});

// ===========================================================================
// FIX 3 — edit PRESERVES accumulated child state
// ===========================================================================

it('preserves accumulated child state on a body-only edit re-carrying the original snapshot', function (): void {
    $a = fixActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = fixChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148', 'dc8f4435-2c64-e562-95f3-3e636b555252', '87d7fb39-42de-bc5c-1a11-682f600495ee']);

    // Send with the node's INITIAL snapshot (count 0). The child row seeds from it.
    $message = fixSendCounter($channel, $a, instanceId: 'cnt-1', data: ['label' => 'Votes', 'count' => 0]);

    expect(CounterExtension::query()->where('instance_id', 'cnt-1')->firstOrFail()->getAttribute('data'))
        ->toBe(['label' => 'Votes', 'count' => 0]);

    // Advance the instance to count 3 via THREE real actions (distinct actors).
    fixPost($message, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => 'm1'], '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertOk();
    fixPost($message, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => 'm2'], 'dc8f4435-2c64-e562-95f3-3e636b555252')->assertOk();
    fixPost($message, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => 'm3'], '87d7fb39-42de-bc5c-1a11-682f600495ee')->assertOk();

    $advanced = CounterExtension::query()->where('instance_id', 'cnt-1')->firstOrFail()->getAttribute('data');
    expect($advanced['count'])->toBe(3)
        ->and($advanced['voters'])->toBe(['717982dd-6ff5-72fd-8e4c-2d9ceb205148', 'dc8f4435-2c64-e562-95f3-3e636b555252', '87d7fb39-42de-bc5c-1a11-682f600495ee']);

    // Edit the message — body changes, the document STILL carries the SAME extension
    // node with its ORIGINAL initial snapshot (count 0). The accumulated `data` must
    // be PRESERVED (count stays 3), NOT reset to the snapshot.
    fixService()->edit($message->fresh(), new EditMessageData(body: '', content: ChatomDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'extension', 'attrs' => [
                'ext' => CounterExtensionFixture::SLUG,
                'instanceId' => 'cnt-1',
                'version' => 1,
                'fallbackText' => '[counter] edited',
                'data' => ['label' => 'Votes', 'count' => 0],
            ]],
        ],
    ])));

    $preserved = CounterExtension::query()->where('instance_id', 'cnt-1')->firstOrFail()->getAttribute('data');

    expect($preserved['count'])->toBe(3)
        ->and($preserved['voters'])->toBe(['717982dd-6ff5-72fd-8e4c-2d9ceb205148', 'dc8f4435-2c64-e562-95f3-3e636b555252', '87d7fb39-42de-bc5c-1a11-682f600495ee'])
        ->and(CounterExtension::query()->count())->toBe(1);
});

it('CREATES and seeds a brand-new instance row added on edit while preserving the existing one', function (): void {
    $a = fixActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = fixChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);

    $message = fixSendCounter($channel, $a, instanceId: 'cnt-1', data: ['label' => 'Votes', 'count' => 0]);

    // Advance cnt-1 to a non-initial state so we can prove it is untouched.
    fixPost($message, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => 'm1'], '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertOk();
    expect(CounterExtension::query()->where('instance_id', 'cnt-1')->firstOrFail()->getAttribute('data')['count'])->toBe(1);

    // Edit to ADD a brand-new instance cnt-2 alongside cnt-1.
    fixService()->edit($message->fresh(), new EditMessageData(body: '', content: ChatomDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'extension', 'attrs' => [
                'ext' => CounterExtensionFixture::SLUG,
                'instanceId' => 'cnt-1',
                'version' => 1,
                'fallbackText' => '[c1]',
                'data' => ['label' => 'Votes', 'count' => 0],
            ]],
            ['type' => 'extension', 'attrs' => [
                'ext' => CounterExtensionFixture::SLUG,
                'instanceId' => 'cnt-2',
                'version' => 1,
                'fallbackText' => '[c2]',
                'data' => ['label' => 'Second', 'count' => 7],
            ]],
        ],
    ])));

    expect(CounterExtension::query()->count())->toBe(2)
        // existing instance preserved at its accumulated state
        ->and(CounterExtension::query()->where('instance_id', 'cnt-1')->firstOrFail()->getAttribute('data')['count'])->toBe(1)
        // brand-new instance created + seeded from its snapshot
        ->and(CounterExtension::query()->where('instance_id', 'cnt-2')->firstOrFail()->getAttribute('data'))
        ->toBe(['label' => 'Second', 'count' => 7]);
});

it('DELETES an instance row when its node is removed on edit', function (): void {
    $a = fixActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = fixChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);

    $message = fixSendCounter($channel, $a, instanceId: 'cnt-1', data: ['label' => 'Votes', 'count' => 0]);
    fixPost($message, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => 'm1'], '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertOk();

    expect(CounterExtension::query()->where('instance_id', 'cnt-1')->exists())->toBeTrue();

    // Edit to a plain-text doc with NO extension nodes: the stateful row is pruned.
    fixService()->edit($message->fresh(), new EditMessageData(body: 'just text now'));

    expect(CounterExtension::query()->where('instance_id', 'cnt-1')->exists())->toBeFalse()
        ->and(CounterExtension::query()->count())->toBe(0);
});
