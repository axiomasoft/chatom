<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Channels\Data\ChannelTypeDefinition;
use Chatom\Channels\Models\Channel;
use Chatom\ChatManager;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Internal\Services\ExtensionActionService;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Internal\Data\EditMessageInput;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Exceptions\ReceiptConflictException;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Testkit\DriverTesting;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Chatom\Testkit\Internal\Services\CounterExtension;
use Chatom\Testkit\Internal\Services\CounterExtensionFixture;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;

/**
 * Drives the INTERACTIVE action round-trip end-to-end through the in-tests `test.counter` fixture kind — the ReactionService
 * discipline applied to extension nodes: resolve the node by instanceId, run the
 * kind's handler inside a transaction, advance the typed child row, and fan
 * `extension.updated` out ONLY on a real transition.
 *
 * The HTTP edge POSTs {prefix}/messages/{message}/nodes/{instance}/actions in
 * the chatom.user group (ExtensionActionController -> ExtensionActionService -> the
 * CounterHandler that owns authz + the idempotent transition). A header-driven
 * ActorProvider (mirrors HttpAccessLayerTest / SendExtensionContentTest) lets each
 * case act as a concrete member via X-Chatom-Actor; a spy BroadcastDriver
 * records the after-commit fan-out so the
 * exact broadcast event/payload — and its ABSENCE on a no-op / idempotent retry —
 * is asserted.
 *
 * The fixture's child table lives outside the default-space schema RefreshDatabase
 * owns, so install()/uninstall() create and drop it by hand — the
 * StatefulExtensionStorageTest discipline. Runs on the default-space SQLite schema
 * with the spy broadcast driver. Stored `data` is compared with toBeSameJson: MySQL JSON
 * normalises object key order.
 */
uses(DatabaseMigrations::class);

beforeEach(function (): void {
    // Route the default space's broadcast fan-out into the spy registered per test.
    ChatomConfig::set('chatom.drivers.broadcast', 'spy');

    $resolver = new class implements ActorProvider
    {
        use ProvidesTestActorType;

        public function fromRequest(Request $request): ?Actor
        {
            $id = $request->header('X-Chatom-Actor');

            return $id === null || $id === '' ? null : actionActor($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return actionActor($id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);

    // Register the spy broadcast driver up front so the send path's message.created
    // fan-out (BroadcastMessage pipe) lands somewhere too — the action-event
    // assertions filter on the 'extension.updated' event name regardless.
    $this->spy = registerActionBroadcastSpy();

    // Register test.counter into the bound registry AND create its child table, so
    // a send carrying a test.counter node validates, attaches a child row, and is
    // actionable.
    CounterExtensionFixture::install();
});

afterEach(function (): void {
    CounterExtensionFixture::uninstall();
});

// ---------------------------------------------------------------------------
// Fixtures — Actor stub, channel/member helpers, counter document, spy driver
// ---------------------------------------------------------------------------

function actionActor(string|int $id = '717982dd-6ff5-72fd-8e4c-2d9ceb205148'): Actor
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
 * A persisted channel plus an active membership for each given actor identifier (Member
 * role on the messaging preset, which grants InteractWithExtension).
 *
 * @param  array<int, string>  $memberIds
 */
function actionChannel(array $memberIds = ['717982dd-6ff5-72fd-8e4c-2d9ceb205148'], string $type = 'messaging'): Channel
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

function actionService(): MessageService
{
    return app(MessageService::class);
}

/**
 * Send a message carrying a single counter `extension` node and return it. The
 * sender is a member so AuthorizeSender lets the send through.
 *
 * @param  array<string, mixed>  $data
 */
function sendCounterMessage(Channel $channel, Actor $sender, string $instanceId = 'cnt-1', array $data = ['label' => 'Votes', 'count' => 0]): Message
{
    return actionService()->send(new SendMessageInput(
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
 * A spy BroadcastDriver registered as 'spy' on the singleton ChatManager, recording
 * every toChannel() call (event + payload) for assertion (mirrors
 * the channel-only broadcast spy).
 */
function registerActionBroadcastSpy(): stdClass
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
 * Every recorded spy call carrying the given broadcast event name.
 *
 * @return array<int, array{channelId: string, event: string, payload: array<string, mixed>}>
 */
function actionCallsFor(stdClass $spy, string $event): array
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
function postAction(Message $message, string $instanceId, array $body, string $actor): TestResponse
{
    return test()->postJson(
        route('chatom.nodes.actions', ['message' => $message->getKey(), 'instance' => $instanceId]),
        $body,
        ['X-Chatom-Actor' => $actor],
    );
}

// ===========================================================================
// 1. action round-trip happy — child row advances, response is the actor's projection
// ===========================================================================

it('advances the child row and returns the actor projection on a real action', function (): void {
    $sender = actionActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = actionChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
    $message = sendCounterMessage($channel, $sender);

    // The freshly-sent child row starts at the node snapshot (count 0, no voters).
    expect(CounterExtension::query()->where('instance_id', 'cnt-1')->firstOrFail()->getAttribute('data'))
        ->toBeSameJson(['label' => 'Votes', 'count' => 0]);

    postAction($message, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => 'k1'], '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertOk()
        // the REST body is the actor's PROJECTED state ({count, voted}), the source
        // of truth for the actor's own view
        ->assertJsonPath('data.count', 1)
        ->assertJsonPath('data.voted', true)
        ->assertJsonPath('data.instanceId', 'cnt-1');

    // The typed child row advanced: the voter set now carries the actor, count = 1.
    $row = CounterExtension::query()->where('instance_id', 'cnt-1')->firstOrFail();

    expect($row->getAttribute('data')['count'])->toBe(1)
        ->and($row->getAttribute('data')['voters'])->toBe(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
});

// ===========================================================================
// 2. authz deny — non-member 404 (the message is invisible) / member-without-grant / muted member 403, no change
// ===========================================================================

it('denies the action and changes nothing for an unauthorized actor', function (string $actorId, int $status, callable $arrange): void {
    $sender = actionActor('72122ce9-6bfe-c66e-2396-d2e25225d70a');
    $channel = actionChannel(['72122ce9-6bfe-c66e-2396-d2e25225d70a']);
    $message = sendCounterMessage($channel, $sender);

    $arrange($channel, $actorId);

    $spy = registerActionBroadcastSpy();

    postAction($message, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => 'k1'], $actorId)
        ->assertStatus($status);

    // No state change: the child row stays at the sent snapshot.
    expect(CounterExtension::query()->where('instance_id', 'cnt-1')->firstOrFail()->getAttribute('data'))
        ->toBeSameJson(['label' => 'Votes', 'count' => 0])
        // ...and no extension.updated crossed the transport.
        ->and(actionCallsFor($spy, 'extension.updated'))->toBe([]);
})->with([
    // a non-member: never joined the channel
    'non-member' => ['bed945e0-718a-8762-91b2-2dd13f70586a', 404, function (Channel $channel, string $actorId): void {}],
    // a member WITHOUT the InteractWithExtension grant: a custom type that grants
    // the member role nothing (no interaction grant) — membership alone is not enough
    'member without grant' => ['95cf9869-b2e0-edff-f0ba-fb4ffea27a70', 403, function (Channel $channel, string $actorId): void {
        ungrantedChannelType();
        $channel->forceFill(['type' => 'no-interact'])->save();
        ChannelMember::query()->create([
            'channel_id' => $channel->getKey(),
            'actor_type' => 'user', 'actor_id' => $actorId,
            'channel_role' => MemberRole::Member,
            'joined_at' => now(),
            'notifications' => true,
        ]);
    }],
    // a muted member: holds the grant but muted_until is in the future
    'muted member' => ['fc9314d4-d3b1-08a4-012b-70b19f965d6a', 403, function (Channel $channel, string $actorId): void {
        ChannelMember::query()->create([
            'channel_id' => $channel->getKey(),
            'actor_type' => 'user', 'actor_id' => $actorId,
            'channel_role' => MemberRole::Member,
            'joined_at' => now(),
            'notifications' => true,
            'muted_until' => now()->addHour(),
        ]);
    }],
]);

// ===========================================================================
// 3. idempotent retry — same key no double-apply, no second event; new key advances
// ===========================================================================

it('does not double-apply a retried idempotency key and fires no second event', function (): void {
    $sender = actionActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = actionChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
    $message = sendCounterMessage($channel, $sender);

    $spy = registerActionBroadcastSpy();

    // First action: a real transition — count 1, one extension.updated.
    postAction($message, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => 'k1'], '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertOk()
        ->assertJsonPath('data.count', 1);

    // SAME key replayed: short-circuits to the current aggregate, no re-run, no
    // second broadcast.
    postAction($message, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => 'k1'], '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertOk()
        ->assertJsonPath('data.count', 1);

    expect(CounterExtension::query()->where('instance_id', 'cnt-1')->firstOrFail()->getAttribute('data')['count'])->toBe(1)
        ->and(actionCallsFor($spy, 'extension.updated'))->toHaveCount(1);

    // A DIFFERENT key from the SAME actor is a fresh action — but the handler's own
    // voter-set is idempotent, so the count holds at 1 and no further event fires
    // (the row did not change). The guard is per-key; the handler is per-voter.
    postAction($message, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => 'k2'], '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertOk()
        ->assertJsonPath('data.count', 1);

    expect(actionCallsFor($spy, 'extension.updated'))->toHaveCount(1);
});

it('advances again under a different idempotency key from a different actor', function (): void {
    $sender = actionActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = actionChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148', 'dc8f4435-2c64-e562-95f3-3e636b555252']);
    $message = sendCounterMessage($channel, $sender);

    $spy = registerActionBroadcastSpy();

    postAction($message, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => 'k1'], '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertOk()
        ->assertJsonPath('data.count', 1);

    // A different actor with a different key is a genuine new vote: count advances
    // to 2 and a second extension.updated fans out.
    postAction($message, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => 'k2'], 'dc8f4435-2c64-e562-95f3-3e636b555252')
        ->assertOk()
        ->assertJsonPath('data.count', 2)
        ->assertJsonPath('data.voted', true);

    expect(CounterExtension::query()->where('instance_id', 'cnt-1')->firstOrFail()->getAttribute('data')['count'])->toBe(2)
        ->and(actionCallsFor($spy, 'extension.updated'))->toHaveCount(2);
});

// ===========================================================================
// 4. no-op action — no state change, no event, response returns current state
// ===========================================================================

it('fires no extension.updated for an action that yields no state change', function (): void {
    $sender = actionActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = actionChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
    $message = sendCounterMessage($channel, $sender);

    $spy = registerActionBroadcastSpy();

    // An unknown action_id: the handler authorizes, recognises no increment, and
    // returns the current projection without touching the row — a no-op, so no
    // event fans out.
    postAction($message, 'cnt-1', ['action_id' => 'noop', 'idempotency_key' => 'k1'], '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertOk()
        ->assertJsonPath('data.count', 0)
        ->assertJsonPath('data.voted', false);

    expect(CounterExtension::query()->where('instance_id', 'cnt-1')->firstOrFail()->getAttribute('data'))
        ->toBeSameJson(['label' => 'Votes', 'count' => 0])
        ->and(actionCallsFor($spy, 'extension.updated'))->toBe([]);
});

// ===========================================================================
// 5. extension.updated broadcast — exact payload keys, AGGREGATE data (no `voted`)
// ===========================================================================

it('fans extension.updated after commit with the exact aggregate payload', function (): void {
    $sender = actionActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = actionChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
    $message = sendCounterMessage($channel, $sender);

    $spy = registerActionBroadcastSpy();

    postAction($message, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => 'broadcast-key'], '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertOk();

    $calls = actionCallsFor($spy, 'extension.updated');

    expect($calls)->toHaveCount(1)
        ->and($calls[0]['channelId'])->toBe((string) $channel->getKey());

    $payload = $calls[0]['payload']['data'];

    expect(array_keys($payload))->toEqualCanonicalizing([
        'message_id', 'channel_id', 'instance_id', 'type', 'version', 'data', 'actor', 'idempotency_key',
    ])
        ->and($payload['message_id'])->toBe((string) $message->getKey())
        ->and($payload['channel_id'])->toBe((string) $channel->getKey())
        ->and($payload['instance_id'])->toBe('cnt-1')
        ->and($payload['type'])->toBe(CounterExtensionFixture::SLUG)
        ->and($payload['version'])->toBe(1)
        ->and($payload['actor']['id'])->toBe('717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->and($payload['idempotency_key'])->toBe('broadcast-key')
        ->and($payload['data'])->toBeSameJson(['label' => 'Votes', 'count' => 1, 'voters' => ['717982dd-6ff5-72fd-8e4c-2d9ceb205148']])
        ->and($payload['data'])->not->toHaveKey('voted')
        ->and($calls[0]['payload']['chatomspace'])->toBe('default')
        ->and($calls[0]['payload']['type'])->toBe('chatom.extension.updated');
});

// ===========================================================================
// 7. edit-path child reconcile — ADD creates, CHANGE updates, REMOVE deletes
// ===========================================================================

it('reconciles stateful child rows on edit: add creates, change updates, remove deletes', function (): void {
    $sender = actionActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = actionChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);

    // Send with ONE counter node (cnt-a). One child row exists.
    $message = sendCounterMessage($channel, $sender, instanceId: 'cnt-a', data: ['label' => 'A', 'count' => 1]);

    expect(CounterExtension::query()->count())->toBe(1)
        ->and(CounterExtension::query()->where('instance_id', 'cnt-a')->firstOrFail()->getAttribute('data'))
        ->toBeSameJson(['label' => 'A', 'count' => 1]);

    // Edit re-carrying cnt-a (with a DIFFERENT snapshot) AND adding a new instance
    // cnt-b. Both rows present after the edit; cnt-b is created+seeded, but cnt-a's
    // accumulated `data` is PRESERVED — a body-only edit must not zero stateful state.
    //
    // This assertion was adjusted after review. It previously expected cnt-a's
    // `data` to be OVERWRITTEN to the new snapshot ['label' => 'A2', 'count' => 9]
    // (the old, unsafe updateOrCreate behavior that reset accumulated votes/counters
    // on every edit). The writer now distinguishes CREATE (seed) from UPDATE (preserve
    // `data`), so an edit re-carrying cnt-a KEEPS its accumulated ['label' => 'A',
    // 'count' => 1] regardless of the resent snapshot.
    actionService()->edit($message->fresh(), EditMessageInput::forMessage($message->fresh(), body: '', content: MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'extension', 'attrs' => [
                'ext' => CounterExtensionFixture::SLUG,
                'instanceId' => 'cnt-a',
                'version' => 1,
                'fallbackText' => '[a]',
                'data' => ['label' => 'A2', 'count' => 9],
            ]],
            ['type' => 'extension', 'attrs' => [
                'ext' => CounterExtensionFixture::SLUG,
                'instanceId' => 'cnt-b',
                'version' => 1,
                'fallbackText' => '[b]',
                'data' => ['label' => 'B', 'count' => 2],
            ]],
        ],
    ])), actionActor((string) $message->sender_id));

    expect(CounterExtension::query()->count())->toBe(2)
        // cnt-a's accumulated `data` SURVIVES the body-only edit (state preservation).
        ->and(CounterExtension::query()->where('instance_id', 'cnt-a')->firstOrFail()->getAttribute('data'))
        ->toBeSameJson(['label' => 'A', 'count' => 1])
        // cnt-b is a genuinely-new instance: created and seeded from its snapshot.
        ->and(CounterExtension::query()->where('instance_id', 'cnt-b')->firstOrFail()->getAttribute('data'))
        ->toBeSameJson(['label' => 'B', 'count' => 2]);

    // Edit again to REMOVE cnt-a (keep only cnt-b): cnt-a's row is deleted.
    actionService()->edit($message->fresh(), EditMessageInput::forMessage($message->fresh(), body: '', content: MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'extension', 'attrs' => [
                'ext' => CounterExtensionFixture::SLUG,
                'instanceId' => 'cnt-b',
                'version' => 1,
                'fallbackText' => '[b]',
                'data' => ['label' => 'B', 'count' => 2],
            ]],
        ],
    ])), actionActor((string) $message->sender_id));

    expect(CounterExtension::query()->count())->toBe(1)
        ->and(CounterExtension::query()->where('instance_id', 'cnt-a')->exists())->toBeFalse()
        ->and(CounterExtension::query()->where('instance_id', 'cnt-b')->exists())->toBeTrue();

    // Edit to a plain-text doc with NO extension nodes: every stateful row is pruned.
    actionService()->edit($message->fresh(), EditMessageInput::forMessage($message->fresh(), body: 'just text now'), actionActor((string) $message->sender_id));

    expect(CounterExtension::query()->count())->toBe(0);
});

// ===========================================================================
// 8. error contract — unknown instanceId 404, render-only/non-interactive 422
// ===========================================================================

it('returns 404 for an action on an unknown instanceId', function (): void {
    $sender = actionActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = actionChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
    $message = sendCounterMessage($channel, $sender);

    postAction($message, 'b6957d04-6266-83da-3854-974e02e35fdd', ['action_id' => 'increment', 'idempotency_key' => 'k1'], '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertNotFound()
        ->assertJsonPath('code', 'extension_instance_not_found');
});

it('returns 422 for an action on a render-only / non-interactive extension', function (): void {
    $sender = actionActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = actionChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);

    // chatom.link-card is a registered render-only (non-interactive) built-in.
    $message = actionService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: MessageDocument::fromArray([
            'type' => 'doc',
            'content' => [
                ['type' => 'extension', 'attrs' => [
                    'ext' => 'chatom.link-card',
                    'instanceId' => 'lc-1',
                    'version' => 1,
                    'fallbackText' => '[card] chatom.dev',
                    'data' => ['url' => 'https://chatom.dev', 'title' => 'Chatom'],
                ]],
            ],
        ]),
    ));

    postAction($message, 'lc-1', ['action_id' => 'press', 'idempotency_key' => 'k1'], '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertStatus(422)
        ->assertJsonPath('code', 'extension_not_interactive');
});

// ===========================================================================
// validation — action_id and idempotency_key are required (FormRequest)
// ===========================================================================

it('rejects a body missing the required action_id and idempotency_key', function (): void {
    $sender = actionActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = actionChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
    $message = sendCounterMessage($channel, $sender);

    postAction($message, 'cnt-1', [], '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertStatus(422)
        ->assertJsonFragment(['pointer' => '#/action_id'])->assertJsonFragment(['pointer' => '#/idempotency_key']);
});

it('rejects action request strings beyond their documented bounds before any transition', function (string $field, int $length): void {
    $sender = actionActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = actionChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
    $message = sendCounterMessage($channel, $sender);
    $spy = registerActionBroadcastSpy();

    postAction($message, 'cnt-1', array_replace(
        ['action_id' => 'increment', 'idempotency_key' => 'bounds'], [$field => str_repeat('x', $length)],
    ), '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertUnprocessable()
        ->assertJsonFragment(['pointer' => '#/'.$field]);

    expect(CounterExtension::query()->sole()->getAttribute('data')['count'])->toBe(0)
        ->and(actionCallsFor($spy, 'extension.updated'))->toBe([]);
})->with(['action id' => ['action_id', 65], 'idempotency key' => ['idempotency_key', 129]]);

it('accepts the action and idempotency string bounds through the request and replays a maximum length receipt', function (): void {
    $sender = actionActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = actionChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
    $message = sendCounterMessage($channel, $sender);
    $spy = registerActionBroadcastSpy();

    postAction($message, 'cnt-1', ['action_id' => str_repeat('n', 64), 'idempotency_key' => 'maximum-action'], '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertOk()->assertJsonPath('data.count', 0);

    for ($attempt = 0; $attempt < 2; $attempt++) {
        postAction($message, 'cnt-1', ['action_id' => 'increment', 'idempotency_key' => str_repeat('k', 128)], '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
            ->assertOk()->assertJsonPath('data.count', 1);
    }

    expect(CounterExtension::query()->sole()->getAttribute('data')['count'])->toBe(1)
        ->and(actionCallsFor($spy, 'extension.updated'))->toHaveCount(1);
});

// ===========================================================================
// direct-service guard — a null idempotency key disables dedup (no double-apply
// guard), proving the cache guard is keyed on the supplied key, not implicit.
// ===========================================================================

it('short-circuits a retried key directly through the service without re-running the handler', function (): void {
    $sender = actionActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = actionChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
    $message = sendCounterMessage($channel, $sender);

    $service = app(ExtensionActionService::class);

    $first = $service->act(
        message: $message,
        instanceId: 'cnt-1',
        actionId: 'increment',
        value: null,
        actor: $sender,
        idempotencyKey: 'svc-k1',
        space: 'default',
    );

    expect($first['count'])->toBe(1)
        ->and($first['voted'])->toBeTrue();

    // A retry with the same key returns the actor projection and does not run
    // the handler again.
    $retry = $service->act(
        message: $message->fresh(),
        instanceId: 'cnt-1',
        actionId: 'increment',
        value: null,
        actor: $sender,
        idempotencyKey: 'svc-k1',
        space: 'default',
    );

    expect($retry['count'])->toBe(1)
        ->and($retry['voted'])->toBeTrue()
        ->and(CounterExtension::query()->where('instance_id', 'cnt-1')->firstOrFail()->getAttribute('data')['count'])->toBe(1);
});

it('conflicts when the same key carries a different action and writes nothing new', function (): void {
    $sender = actionActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = actionChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
    $message = sendCounterMessage($channel, $sender);
    $service = app(ExtensionActionService::class);

    $service->act(
        message: $message,
        instanceId: 'cnt-1',
        actionId: 'increment',
        value: null,
        actor: $sender,
        idempotencyKey: 'svc-conflict',
        space: 'default',
    );

    expect(fn () => $service->act(
        message: $message->fresh() ?? $message,
        instanceId: 'cnt-1',
        actionId: 'other',
        value: null,
        actor: $sender,
        idempotencyKey: 'svc-conflict',
        space: 'default',
    ))->toThrow(ReceiptConflictException::class);

    expect(CounterExtension::query()->where('instance_id', 'cnt-1')->firstOrFail()->getAttribute('data')['count'])->toBe(1);
});

/**
 * Register a `no-interact` channel type identical to messaging but whose Member
 * role is granted NOTHING (so canInteract is false for a member) — proves the
 * grant gate is distinct from membership.
 */
function ungrantedChannelType(): void
{
    $registry = channelTypesFixture(config('chatom.channel_types', []));
    $registry = channelTypeRegistryFixture($registry, 'no-interact', (new ChannelTypeDefinition)->with(grants: [
        MemberRole::Member->value => [],
    ]));
    app()->instance(ChannelTypeRegistry::class, $registry);
}
