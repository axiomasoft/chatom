<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Channels\Data\ChannelTypeDefinition;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Internal\Services\ExtensionActionService;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Internal\Data\EditMessageInput;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Exceptions\ReceiptIntentException;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Testkit\DriverTesting;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Chatom\Testkit\Internal\Services\CounterExtension;
use Chatom\Testkit\Internal\Services\CounterExtensionFixture;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * Pins three extension-action review fixes as named, explicit cases —
 * complementing ExtensionActionRoundTripTest (which proves the happy round-trip) with
 * the regression guards the review demanded:
 *
 *   AUTHORIZE BEFORE instance resolution. A non-member, an ungranted member
 *           and a muted member ALL get a uniform 403 (action_not_allowed) regardless
 *           of whether the targeted instance is unknown, render-only or a real
 *           interactive instance — so existence/interactivity never leaks to someone
 *           who may not interact. A granted member still sees the normal
 *           404-unknown / 422-render-only / 200-real behaviour.
 *
 *   ATOMIC receipt-backed idempotency. A replayed idempotency key never
 *           double-applies (state advances once, ExtensionUpdated fires once); a fresh
 *           key advances again. Process-local cache entries are not completed actions;
 *           the durable receipt owns replay protection.
 *
 *   EDIT PRESERVES accumulated child state. A counter advanced to a non-initial
 *           state via real actions keeps its accumulated `data` when the message is
 *           later edited (body-only) while the document still carries the node's
 *           ORIGINAL snapshot — the edit must not zero votes. Adding a brand-new
 *           instance still seeds its row; removing a node still deletes its row.
 *
 * Mirrors ExtensionActionRoundTripTest's harness: header-driven ActorProvider
 * (X-Chatom-Actor), a spy BroadcastDriver registered as 'spy', and
 * CounterExtensionFixture::install()/uninstall() owning the child table outside the
 * RefreshDatabase-managed default-space schema. Helper names are prefixed `fix*` to
 * avoid colliding with the round-trip file's top-level helpers (Pest loads both into
 * one process).
 */
uses(DatabaseMigrations::class);

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'spy');

    $resolver = new class implements ActorProvider
    {
        use ProvidesTestActorType;

        public function fromRequest(Request $request): ?Actor
        {
            $id = $request->header('X-Chatom-Actor');

            return $id === null || $id === '' ? null : fixActor($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return fixActor($id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);

    CounterExtensionFixture::register();
    CounterExtensionFixture::migrate();
    $this->spy = fixBroadcastSpy();
});

afterEach(function (): void {
    CounterExtensionFixture::uninstall();
});

// ---------------------------------------------------------------------------
// Harness — Actor stub, channel/member helpers, counter send, spy driver
// ---------------------------------------------------------------------------

function fixActor(string|int $id = '717982dd-6ff5-72fd-8e4c-2d9ceb205148'): Actor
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
            return 'Member '.$this->id;
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

/**
 * A persisted channel plus an active Member membership for each given actor identifier (the
 * messaging preset grants Member the InteractWithExtension action).
 *
 * @param  array<int, string>  $memberIds
 */
function fixChannel(array $memberIds = ['717982dd-6ff5-72fd-8e4c-2d9ceb205148'], string $type = 'messaging'): Channel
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

function fixService(): MessageService
{
    return app(MessageService::class);
}

/**
 * Send a message carrying a single counter `extension` node and return it.
 *
 * @param  array<string, mixed>  $data
 */
function fixSendCounter(Channel $channel, Actor $sender, string $instanceId = 'cnt-1', array $data = ['label' => 'Votes', 'count' => 0]): Message
{
    return fixService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: MessageDocument::fromArray([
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
function fixSendLinkCard(Channel $channel, Actor $sender, string $instanceId = 'lc-1'): Message
{
    return fixService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: MessageDocument::fromArray([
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
 * Every recorded spy call carrying the given broadcast event name.
 *
 * @return array<int, array{channelId: string, event: string, payload: array<string, mixed>}>
 */
function fixCallsFor(stdClass $spy, string $event): array
{
    app(DeliveryRelay::class)->processSpace(SpaceId::from('default'), 100, allOrigins: true);

    return array_values(array_filter(
        $spy->channelCalls,
        static fn (array $call): bool => $call['event'] === 'chatom.'.$event,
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
        route('chatom.nodes.actions', ['message' => $message->getKey(), 'instance' => $instanceId]),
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
    $registry = channelTypesFixture(config('chatom.channel_types', []));
    $registry = channelTypeRegistryFixture($registry, 'no-interact', (new ChannelTypeDefinition)->with(grants: [
        MemberRole::Member->value => [],
    ]));
    app()->instance(ChannelTypeRegistry::class, $registry);
}

// ===========================================================================
// authorize BEFORE instance resolution → UNIFORM 403, no info leak
//
// A non-member must NOT be able to distinguish instance state from the response:
// whether the instanceId is unknown, render-only, or a real interactive instance,
// they get the SAME 404 (message_not_found: the message is invisible to them) — never
// a 422 or a state-dependent answer (which would reveal existence / interactivity). A
// uniform 403 holds for a member WITHOUT the grant and for a muted member.
// ===========================================================================

it('returns a uniform 404 for a NON-MEMBER regardless of the instance state', function (string $variant, string $targetInstanceId): void {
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
    // a non-member sees the SAME 404 with the SAME error code — existence and
    // interactivity are NOT leaked. A member would see 404 / 422 / 200 respectively.
    fixPost($message, $targetInstanceId, ['action_id' => 'increment', 'idempotency_key' => 'k1'], 'bed945e0-718a-8762-91b2-2dd13f70586a')
        ->assertNotFound()
        ->assertJsonPath('code', 'message_not_found');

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
        'actor_type' => 'user', 'actor_id' => '95cf9869-b2e0-edff-f0ba-fb4ffea27a70',
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    $spy = fixBroadcastSpy();

    fixPost($message, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => 'k1'], '95cf9869-b2e0-edff-f0ba-fb4ffea27a70')
        ->assertForbidden()
        ->assertJsonPath('code', 'action_not_allowed');

    expect(CounterExtension::query()->where('instance_id', 'cnt-1')->firstOrFail()->getAttribute('data'))
        ->toBeSameJson(['label' => 'Votes', 'count' => 0])
        ->and(fixCallsFor($spy, 'extension.updated'))->toBe([]);
});

it('returns a uniform 403 for a MUTED member on a real instance', function (): void {
    $sender = fixActor('72122ce9-6bfe-c66e-2396-d2e25225d70a');
    $channel = fixChannel(['72122ce9-6bfe-c66e-2396-d2e25225d70a']);
    $message = fixSendCounter($channel, $sender);

    // 'fc9314d4-d3b1-08a4-012b-70b19f965d6a' holds the grant but is muted into the future.
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => 'fc9314d4-d3b1-08a4-012b-70b19f965d6a',
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
        'muted_until' => now()->addHour(),
    ]);

    $spy = fixBroadcastSpy();

    fixPost($message, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => 'k1'], 'fc9314d4-d3b1-08a4-012b-70b19f965d6a')
        ->assertForbidden()
        ->assertJsonPath('code', 'action_not_allowed');

    expect(CounterExtension::query()->where('instance_id', 'cnt-1')->firstOrFail()->getAttribute('data'))
        ->toBeSameJson(['label' => 'Votes', 'count' => 0])
        ->and(fixCallsFor($spy, 'extension.updated'))->toBe([]);
});

it('still gives a GRANTED member the normal 404 / 422 / 200 (existence is not hidden from them)', function (): void {
    $sender = fixActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = fixChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
    $counter = fixSendCounter($channel, $sender);

    // unknown instanceId -> 404 (a member is allowed to learn it does not exist)
    fixPost($counter, 'nope', ['action_id' => 'increment', 'idempotency_key' => 'k1'], '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertNotFound()
        ->assertJsonPath('code', 'extension_instance_not_found');

    // render-only instance -> 422 (a member learns it is not interactive)
    $card = fixSendLinkCard($channel, $sender, instanceId: 'lc-1');
    fixPost($card, 'lc-1', ['action_id' => 'press', 'idempotency_key' => 'k1'], '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertStatus(422)
        ->assertJsonPath('code', 'extension_not_interactive');

    // real interactive instance -> 200
    fixPost($counter, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => 'k1'], '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertOk()
        ->assertJsonPath('data.count', 1);
});

// ===========================================================================
// atomic idempotency + explicit store
// ===========================================================================

it('returns the committed event id on action and replay without confusing actors', function (): void {
    $a = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $b = 'dc8f4435-2c64-e562-95f3-3e636b555252';
    $channel = fixChannel([$a, $b]);
    $message = fixSendCounter($channel, fixActor($a));
    $spy = fixBroadcastSpy();
    $input = ['action_id' => 'increment', 'idempotency_key' => 'same-key'];
    $first = fixPost($message, 'cnt-1', $input, $a)->assertOk();
    $second = fixPost($message, 'cnt-1', $input, $b)->assertOk();
    $noop = fixPost($message, 'cnt-1', ['action_id' => 'noop', 'idempotency_key' => 'noop-key'], $a)->assertOk();
    $repeat = fixPost($message, 'cnt-1', $input, $a)->assertOk();
    $url = route('chatom.nodes.actions.replay', ['message' => $message->getKey(), 'instance' => 'cnt-1']);
    $read = test()->postJson($url, $input, ['X-Chatom-Actor' => $a])->assertOk();
    $outsider = 'a4d83582-544a-4ac9-8ec2-b63ad622584c';
    fixPost($message, 'cnt-1', $input, $outsider)->assertNotFound()->assertJsonMissingPath('event_id');
    test()->postJson($url, $input, ['X-Chatom-Actor' => $outsider])->assertNotFound()->assertJsonMissingPath('event_id');
    $events = fixCallsFor($spy, 'extension.updated');

    expect($events)->toHaveCount(2)
        ->and($first->json('event_id'))->toBeString()->toBe($events[0]['payload']['id'])
        ->and($second->json('event_id'))->toBeString()->toBe($events[1]['payload']['id'])
        ->and($second->json('event_id'))->not->toBe($first->json('event_id'))
        ->and($noop->json())->toHaveKey('event_id', null)
        ->and($repeat->json('event_id'))->toBe($first->json('event_id'))
        ->and($read->json('event_id'))->toBe($first->json('event_id'))
        ->and(CounterExtension::query()->where('instance_id', 'cnt-1')->firstOrFail()->getAttribute('data')['count'])->toBe(2);
});

it('projects only an existing committed action receipt without another action', function (): void {
    $a = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $b = 'dc8f4435-2c64-e562-95f3-3e636b555252';
    $channel = fixChannel([$a, $b]);
    $message = fixSendCounter($channel, fixActor($a));
    $spy = fixBroadcastSpy();
    fixPost($message, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => 'first'], $a)->assertOk();
    fixPost($message, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => 'second'], $b)->assertOk();

    $service = app(ExtensionActionService::class);
    $replay = fn (string $actor, string $key): array => $service->act(
        message: $message, instanceId: 'cnt-1', actionId: 'increment', value: null,
        actor: fixActor($actor), idempotencyKey: $key, receiptOnly: true,
    );
    expect($replay($a, 'first'))->toMatchArray(['count' => 2, 'voted' => true])
        ->and(fn () => $replay($b, 'first'))->toThrow(ReceiptIntentException::class)
        ->and(fn () => $replay($a, 'missing'))->toThrow(ReceiptIntentException::class)
        ->and(CounterExtension::query()->where('instance_id', 'cnt-1')->firstOrFail()->getAttribute('data')['count'])->toBe(2)
        ->and(fixCallsFor($spy, 'extension.updated'))->toHaveCount(2);
});

it('replays only a committed action over HTTP without accepting another actor or unknown key', function (): void {
    $a = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $b = 'dc8f4435-2c64-e562-95f3-3e636b555252';
    $channel = fixChannel([$a, $b]);
    $message = fixSendCounter($channel, fixActor($a));
    $spy = fixBroadcastSpy();
    $input = ['action_id' => 'increment', 'idempotency_key' => 'first'];
    $url = route('chatom.nodes.actions.replay', ['message' => $message->getKey(), 'instance' => 'cnt-1']);
    test()->postJson($url, $input, ['X-Chatom-Actor' => $a])->assertStatus(409);
    fixPost($message, 'cnt-1', $input, $a)->assertOk()->assertJsonPath('data.count', 1);
    fixPost($message, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => 'other'], $b)->assertOk();
    test()->postJson($url, $input, ['X-Chatom-Actor' => $a])->assertOk()->assertJsonPath('data.count', 2)->assertJsonPath('data.voted', true);
    test()->postJson($url, $input, ['X-Chatom-Actor' => $b])->assertStatus(409);
    test()->postJson($url, [...$input, 'value' => 'different'], ['X-Chatom-Actor' => $a])->assertStatus(409);
    ChannelMember::query()->where('channel_id', $channel->getKey())->where('actor_id', $a)->update(['left_at' => now()]);
    test()->postJson($url, $input, ['X-Chatom-Actor' => $a])->assertNotFound();
    expect(CounterExtension::query()->where('instance_id', 'cnt-1')->firstOrFail()->getAttribute('data')['count'])->toBe(2)
        ->and(fixCallsFor($spy, 'extension.updated'))->toHaveCount(2);
});

it('does not turn a replay for another target into a new action or receipt', function (): void {
    $actor = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $channel = fixChannel([$actor]);
    $first = fixSendCounter($channel, fixActor($actor), 'cnt-1');
    $second = fixSendCounter($channel, fixActor($actor), 'cnt-1');
    $spy = fixBroadcastSpy();
    $input = ['action_id' => 'increment', 'idempotency_key' => 'same-key'];
    fixPost($first, 'cnt-1', $input, $actor)->assertOk();
    $table = app(SpaceRegistry::class)->get('default')->table('receipts');
    $before = DB::table($table)->orderBy('client_key')->get()->toArray();

    test()->postJson(
        route('chatom.nodes.actions.replay', ['message' => $second->getKey(), 'instance' => 'cnt-1']),
        $input,
        ['X-Chatom-Actor' => $actor],
    )->assertStatus(409);

    expect(DB::table($table)->orderBy('client_key')->get()->toArray())->toEqual($before)
        ->and(CounterExtension::query()->where('message_id', $second->getKey())->where('instance_id', 'cnt-1')->firstOrFail()->getAttribute('data')['count'])->toBe(0)
        ->and(fixCallsFor($spy, 'extension.updated'))->toHaveCount(1);

    fixPost($second, 'cnt-1', $input, $actor)->assertOk()->assertJsonPath('data.count', 1);
    expect(DB::table($table)->count())->toBe(count($before) + 1)
        ->and(fixCallsFor($spy, 'extension.updated'))->toHaveCount(2);
});

it('does not double-apply a replayed idempotency key and fires ExtensionUpdated only once', function (): void {
    $sender = fixActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = fixChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148', 'dc8f4435-2c64-e562-95f3-3e636b555252']);
    $message = fixSendCounter($channel, $sender);

    $spy = fixBroadcastSpy();

    // First apply with key k1: a real transition.
    fixPost($message, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => 'k1'], '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertOk()
        ->assertJsonPath('data.count', 1);

    // SAME key replayed: actor projection, handler not run again, no second event.
    $replay = fixPost($message, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => 'k1'], '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertOk()
        ->assertJsonPath('data.count', 1)
        ->assertJsonPath('data.voted', true);

    expect($replay->json('data'))->not->toHaveKey('voters');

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

it('keeps dedup on the receipt when the configured cache store is a process-local array', function (): void {
    config()->set('cache.stores.chatom_idem', ['driver' => 'array', 'serialize' => false]);
    cache()->store('chatom_idem')->put('preclaimed', true);

    $sender = fixActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = fixChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
    $message = fixSendCounter($channel, $sender);

    $spy = fixBroadcastSpy();

    fixPost($message, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => 'cfg-k1'], '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertOk()
        ->assertJsonPath('data.count', 1)
        ->assertJsonPath('data.voted', true);

    fixPost($message, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => 'cfg-k1'], '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertOk()
        ->assertJsonPath('data.voted', true);

    expect(CounterExtension::query()->where('instance_id', 'cnt-1')->firstOrFail()->getAttribute('data')['count'])->toBe(1)
        ->and(fixCallsFor($spy, 'extension.updated'))->toHaveCount(1);
});

it('does not treat a cache entry as a completed action', function (): void {
    $store = 'chatom_idem_warn_'.uniqid();
    config()->set("cache.stores.{$store}", ['driver' => 'array', 'serialize' => false]);
    cache()->store($store)->forever('ext-action-claim', true);

    $sender = fixActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = fixChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
    $message = fixSendCounter($channel, $sender);

    fixPost($message, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => 'warn-k1'], '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertOk()
        ->assertJsonPath('data.count', 1)
        ->assertJsonPath('data.voted', true);

    expect(CounterExtension::query()->where('instance_id', 'cnt-1')->firstOrFail()->getAttribute('data')['count'])->toBe(1);
});

// ===========================================================================
// edit PRESERVES accumulated child state
// ===========================================================================

it('preserves accumulated child state on a body-only edit re-carrying the original snapshot', function (): void {
    $a = fixActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = fixChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148', 'dc8f4435-2c64-e562-95f3-3e636b555252', '87d7fb39-42de-bc5c-1a11-682f600495ee']);

    // Send with the node's INITIAL snapshot (count 0). The child row seeds from it.
    $message = fixSendCounter($channel, $a, instanceId: 'cnt-1', data: ['label' => 'Votes', 'count' => 0]);

    expect(CounterExtension::query()->where('instance_id', 'cnt-1')->firstOrFail()->getAttribute('data'))
        ->toBeSameJson(['label' => 'Votes', 'count' => 0]);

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
    fixService()->edit($message->fresh(), EditMessageInput::forMessage($message->fresh(), body: '', content: MessageDocument::fromArray([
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
    ])), fixActor((string) $message->sender_id));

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
    fixService()->edit($message->fresh(), EditMessageInput::forMessage($message->fresh(), body: '', content: MessageDocument::fromArray([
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
    ])), fixActor((string) $message->sender_id));

    expect(CounterExtension::query()->count())->toBe(2)
        // existing instance preserved at its accumulated state
        ->and(CounterExtension::query()->where('instance_id', 'cnt-1')->firstOrFail()->getAttribute('data')['count'])->toBe(1)
        // brand-new instance created + seeded from its snapshot
        ->and(CounterExtension::query()->where('instance_id', 'cnt-2')->firstOrFail()->getAttribute('data'))
        ->toBeSameJson(['label' => 'Second', 'count' => 7]);
});

it('DELETES an instance row when its node is removed on edit', function (): void {
    $a = fixActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = fixChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);

    $message = fixSendCounter($channel, $a, instanceId: 'cnt-1', data: ['label' => 'Votes', 'count' => 0]);
    fixPost($message, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => 'm1'], '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertOk();

    expect(CounterExtension::query()->where('instance_id', 'cnt-1')->exists())->toBeTrue();

    // Edit to a plain-text doc with NO extension nodes: the stateful row is pruned.
    fixService()->edit($message->fresh(), EditMessageInput::forMessage($message->fresh(), body: 'just text now'), fixActor((string) $message->sender_id));

    expect(CounterExtension::query()->where('instance_id', 'cnt-1')->exists())->toBeFalse()
        ->and(CounterExtension::query()->count())->toBe(0);
});
