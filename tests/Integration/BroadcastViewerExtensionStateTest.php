<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Models\Channel;
use Chatom\ChatManager;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Internal\Services\ExtensionActionService;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Poll\Internal\Handlers\PollHandler;
use Chatom\Poll\PollServiceProvider;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Testkit\DriverTesting;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Chatom\Testkit\Internal\Services\CounterExtension;
use Chatom\Testkit\Internal\Services\CounterExtensionFixture;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;

/**
 * Proves slice p3s5b: a real interactive extension transition ADDITIONALLY fans a
 * viewer-scoped `viewer.extension_state` out via BroadcastDriver::toUser(actorId),
 * alongside the UNCHANGED channel `extension.updated` fan-out — so the actor's OTHER
 * sessions reconcile their OWN per-viewer bit (a poll's voted/option_ids) that the
 * shared channel event deliberately omits (it carries only the shared tally). The
 * viewer leg fires ONLY when the kind's handler implements ProvidesViewerProjection
 * (poll does); a kind whose handler does NOT (the in-tests counter) is an honest
 * skip — no viewer-scoped event, no fabricated state.
 *
 * The spy driver here records BOTH toChannel() and toUser() calls, so this file can
 * pin the viewer leg: its event name, the target userId (actorId) and the exact
 * payload { message_id, channel_id, instance_id, type, version, viewer_state,
 * actor_id, idempotency_key }. Everything is driven through the REAL
 * ExtensionActionService round-trip (HTTP edge for poll, direct service for counter),
 * so the SAME real-transition gate that governs `extension.updated` governs
 * `viewer.extension_state`.
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    // Route the default space's broadcast fan-out into the spy registered per test.
    ChatomConfig::set('chatom.drivers.broadcast', 'spy');

    $resolver = new class implements ActorProvider
    {
        use ProvidesTestActorType;

        public function fromRequest(Request $request): ?Actor
        {
            $id = $request->header('X-Chatom-Actor');

            return $id === null || $id === '' ? null : vesActor($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return vesActor($id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);

    $this->spy = registerViewerExtSpy();
});

// ---------------------------------------------------------------------------
// Fixtures
// ---------------------------------------------------------------------------

function vesActor(string|int $id = '717982dd-6ff5-72fd-8e4c-2d9ceb205148'): Actor
{
    return new class($id) implements Actor
    {
        public function __construct(private readonly string|int $id) {}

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
 * @param  array<int, string>  $memberIds
 */
function vesChannel(array $memberIds = ['717982dd-6ff5-72fd-8e4c-2d9ceb205148']): Channel
{
    $channel = Channel::query()->create([
        'type' => 'messaging',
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

function vesService(): MessageService
{
    return app(MessageService::class);
}

/**
 * Send a message carrying a single chatom.poll extension node and return it.
 *
 * @param  array<int, array{id: string, label: string}>  $options
 */
function vesSendPoll(
    Channel $channel,
    Actor $sender,
    string $instanceId = 'poll-1',
    bool $allowMultiselect = false,
    array $options = [
        ['id' => 'A', 'label' => 'Apple'],
        ['id' => 'B', 'label' => 'Banana'],
    ],
): Message {
    return vesService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: MessageDocument::fromArray([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'extension',
                    'attrs' => [
                        'ext' => PollServiceProvider::SLUG,
                        'instanceId' => $instanceId,
                        'version' => 1,
                        'fallbackText' => '[poll]',
                        'data' => [
                            'question' => 'Pick a fruit',
                            'options' => $options,
                            'allowMultiselect' => $allowMultiselect,
                        ],
                    ],
                ],
            ],
        ]),
    ));
}

/**
 * Send a message carrying a single counter `extension` node (a kind whose handler
 * does NOT implement ProvidesViewerProjection) and return it.
 *
 * @param  array<string, mixed>  $data
 */
function vesSendCounter(Channel $channel, Actor $sender, string $instanceId = 'cnt-1', array $data = ['label' => 'Votes', 'count' => 0]): Message
{
    return vesService()->send(new SendMessageInput(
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
 * A spy BroadcastDriver registered as 'spy' recording BOTH channel (toChannel) and
 * viewer (toUser) fan-outs.
 */
function registerViewerExtSpy(): stdClass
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
function vesUserCallsFor(stdClass $spy, string $event): array
{
    return array_values(array_filter(
        $spy->userCalls,
        static fn (array $call): bool => $call['event'] === 'chatom.'.$event,
    ));
}

/**
 * @return array<int, array{channelId: string, event: string, payload: array<string, mixed>}>
 */
function vesChannelCallsFor(stdClass $spy, string $event): array
{
    return array_values(array_filter(
        $spy->channelCalls,
        static fn (array $call): bool => $call['event'] === 'chatom.'.$event,
    ));
}

/**
 * @param  string|array<int, string>  $value
 */
function vesPostVote(Message $message, string $instanceId, string|array $value, string $actor, string $idempotencyKey = 'k1'): TestResponse
{
    return test()->postJson(
        route('chatom.nodes.actions', ['message' => $message->getKey(), 'instance' => $instanceId]),
        ['action_id' => 'vote', 'value' => $value, 'idempotency_key' => $idempotencyKey],
        ['X-Chatom-Actor' => $actor],
    );
}

// ===========================================================================
// AC1: a real poll-vote fans BOTH extension.updated (shared) AND a viewer-scoped
// viewer.extension_state via toUser(actorId) carrying the actor's projected state.
// ===========================================================================

it('fans BOTH extension.updated and a viewer-scoped viewer.extension_state on a real vote', function (): void {
    $sender = vesActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = vesChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
    $message = vesSendPoll($channel, $sender);

    vesPostVote($message, 'poll-1', 'A', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertOk();

    // The shared channel leg is unchanged: exactly one extension.updated to the channel.
    $channelCalls = vesChannelCallsFor($this->spy, 'extension.updated');

    expect($channelCalls)->toHaveCount(1)
        ->and($channelCalls[0]['channelId'])->toBe((string) $channel->getKey())
        // the shared tally carries NO per-viewer voted.
        ->and($channelCalls[0]['payload']['data'])->not->toHaveKey('voted');

    // The viewer leg is scoped to the ACTOR via toUser and carries the per-viewer bit.
    $viewer = vesUserCallsFor($this->spy, 'viewer.extension_state');

    expect($viewer)->toHaveCount(1)
        ->and($viewer[0]['userId'])->toBe('user:717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->and($viewer[0]['payload']['data']['message_id'])->toBe((string) $message->getKey())
        ->and($viewer[0]['payload']['data']['channel_id'])->toBe((string) $channel->getKey())
        ->and($viewer[0]['payload']['data']['instance_id'])->toBe('poll-1')
        ->and($viewer[0]['payload']['data']['type'])->toBe(PollServiceProvider::SLUG)
        ->and($viewer[0]['payload']['data']['version'])->toBe(1)
        ->and($viewer[0]['payload']['chatomactor'])->toBe('user:717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->and($viewer[0]['payload']['data']['idempotency_key'])->toBe('k1')
        // the per-viewer overlay the shared channel event omits — the SAME read-path
        // projectForViewer shape (voted:bool + option_ids), not handle()'s REST shape.
        ->and($viewer[0]['payload']['data']['viewer_state'])->toBe(['voted' => true, 'option_ids' => ['A']]);
});

// ===========================================================================
// AC1 (exact payload keys): the viewer-scoped payload carries exactly the
// documented key set — no more, no less.
// ===========================================================================

it('carries exactly the documented viewer.extension_state payload keys', function (): void {
    $sender = vesActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = vesChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
    $message = vesSendPoll($channel, $sender);

    vesPostVote($message, 'poll-1', 'A', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertOk();

    $payload = vesUserCallsFor($this->spy, 'viewer.extension_state')[0]['payload'];

    expect(array_keys($payload['data']))->toEqualCanonicalizing([
        'message_id', 'channel_id', 'instance_id', 'type', 'version', 'viewer_state', 'actor', 'idempotency_key',
    ])->and($payload)->toHaveKeys(['specversion', 'id', 'source', 'type', 'time', 'datacontenttype', 'dataschema', 'subject', 'chatomspace', 'chatomactor', 'chatomorigin', 'data']);
});

// ===========================================================================
// AC2: fires ONLY on a real transition — a no-op re-vote (recomputed aggregate
// identical, wasChanged() false) fans NEITHER extension.updated NOR the viewer leg.
// ===========================================================================

it('does NOT fan viewer.extension_state again on a no-op re-vote of the same option', function (): void {
    $sender = vesActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = vesChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
    $message = vesSendPoll($channel, $sender);

    // First vote = real transition.
    vesPostVote($message, 'poll-1', 'A', '717982dd-6ff5-72fd-8e4c-2d9ceb205148', idempotencyKey: 'k1')->assertOk();

    // Re-voting the SAME option under a NEW idempotency key (so the service guard does
    // not short-circuit): the recomputed aggregate is identical, wasChanged() is false,
    // so NEITHER leg fires a second time.
    vesPostVote($message, 'poll-1', 'A', '717982dd-6ff5-72fd-8e4c-2d9ceb205148', idempotencyKey: 'k2')->assertOk();

    expect(vesChannelCallsFor($this->spy, 'extension.updated'))->toHaveCount(1)
        ->and(vesUserCallsFor($this->spy, 'viewer.extension_state'))->toHaveCount(1);
});

// ===========================================================================
// AC3: a kind whose handler does NOT implement ProvidesViewerProjection (the counter
// fixture) emits the shared extension.updated but NO viewer-scoped event — honest skip.
// ===========================================================================

it('emits NO viewer-scoped event for a kind whose handler lacks ProvidesViewerProjection', function (): void {
    CounterExtensionFixture::install();

    try {
        $sender = vesActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
        $channel = vesChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
        $message = vesSendCounter($channel, $sender);

        // Drive the counter action directly through the service (real transition path).
        app(ExtensionActionService::class)->act(
            message: $message,
            instanceId: 'cnt-1',
            actionId: 'increment',
            value: null,
            actor: $sender,
            idempotencyKey: 'k1',
            space: 'default',
        );

        // The shared channel leg still fires (a real transition happened)...
        expect(vesChannelCallsFor($this->spy, 'extension.updated'))->toHaveCount(1)
            // ...but the counter handler does NOT implement ProvidesViewerProjection,
            // so ExtensionActionService threads no viewerState and the subscriber skips
            // the viewer-scoped fan-out entirely (honest skip, no fabricated state).
            ->and(vesUserCallsFor($this->spy, 'viewer.extension_state'))->toBe([]);

        // The state DID change (proving the skip is not merely a no-op transition).
        expect(CounterExtension::query()->where('instance_id', 'cnt-1')->firstOrFail()->getAttribute('data')['count'])->toBe(1);
    } finally {
        CounterExtensionFixture::uninstall();
    }
});

// ===========================================================================
// AC4: the viewer_state in the payload equals the handler's projection for that
// (message, instance, actor) — the actor's own ballots (voted / option_ids).
// ===========================================================================

it('carries a viewer_state equal to the handler projectForViewer for that (message, instance, actor)', function (): void {
    $sender = vesActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = vesChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
    $message = vesSendPoll($channel, $sender, allowMultiselect: true);

    // Cast two ballots (A then B) so the projection carries a non-trivial option list.
    vesPostVote($message, 'poll-1', 'A', '717982dd-6ff5-72fd-8e4c-2d9ceb205148', idempotencyKey: 'k-a')->assertOk();
    vesPostVote($message, 'poll-1', 'B', '717982dd-6ff5-72fd-8e4c-2d9ceb205148', idempotencyKey: 'k-b')->assertOk();

    // The last real transition's viewer leg.
    $viewer = vesUserCallsFor($this->spy, 'viewer.extension_state');

    expect($viewer)->toHaveCount(2);

    $carried = end($viewer)['payload']['data']['viewer_state'];

    // What the handler's read-path projection returns for this exact (message,
    // instance, actor) — the { voted, option_ids } overlay.
    $projected = app(PollHandler::class)->projectForViewer('717982dd-6ff5-72fd-8e4c-2d9ceb205148', [
        ['messageId' => (string) $message->getKey(), 'instanceId' => 'poll-1', 'space' => 'default', 'actorType' => 'user'],
    ]);

    $expected = $projected[(string) $message->getKey()]['poll-1'];

    // The carried viewer_state EQUALS the handler's projectForViewer overlay for this
    // exact (message, instance, actor): voted true + both chosen options. Same shape
    // the READ-path viewer_state surfaces, so a subscriber reconciles identically.
    expect($expected)->toBe(['voted' => true, 'option_ids' => ['A', 'B']])
        ->and($carried)->toBe($expected);
});

// ===========================================================================
// AC5: with the Null broadcast driver (no spy) the round-trip stays silent — no
// exception on the viewer-scoped leg.
// ===========================================================================

it('stays silent on the Null broadcast driver', function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');

    $sender = vesActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = vesChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
    $message = vesSendPoll($channel, $sender);

    vesPostVote($message, 'poll-1', 'A', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertOk();

    // Nothing recorded on the spy (it was not the active driver), and no throw.
    expect(vesUserCallsFor($this->spy, 'viewer.extension_state'))->toBe([]);
});
