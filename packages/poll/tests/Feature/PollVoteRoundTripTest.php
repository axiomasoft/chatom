<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Models\Message;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Poll\PollServiceProvider;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Testkit\DriverTesting;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * Drives the chatom.poll vote round-trip end-to-end through the REAL
 * companion-package wiring: the package TestCase registers PollServiceProvider
 * alongside core, so a message sent through the public Messages API carrying a
 * chatom.poll node validates, attaches a poll child row and routes a vote action.
 *
 * The HTTP edge POSTs {prefix}/messages/{message}/nodes/{instance}/actions in
 * the chatom.user group; a header-driven ActorProvider (X-Chatom-Actor) lets each case
 * act as a concrete member, and a spy BroadcastDriver records the after-commit
 * extension.updated fan-out so its exact payload — and its ABSENCE on a no-op re-vote
 * — is asserted. The poll tables ride RefreshDatabase (owned migrations), so no
 * by-hand install/uninstall is needed.
 */
uses(DatabaseMigrations::class);

beforeEach(function (): void {
    // Route the default space's broadcast fan-out into the spy registered per test.
    ChatomConfig::set('chatom.drivers.broadcast', 'spy');

    $resolver = new class implements ActorProvider
    {
        public function type(): string
        {
            return 'user';
        }

        public function kind(): ActorKind
        {
            return ActorKind::Human;
        }

        public function resolveMany(array $ids): array
        {
            return array_combine($ids, array_map(pollActor(...), $ids));
        }

        public function recognizes(Actor $actor): bool
        {
            return true;
        }

        public function fromRequest(Request $request): ?Actor
        {
            $id = $request->header('X-Chatom-Actor');

            return $id === null || $id === '' ? null : pollActor($id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);

    $this->spy = registerPollBroadcastSpy();
});

// ---------------------------------------------------------------------------
// Fixtures — Actor stub, channel/member helpers, poll document, spy driver
// ---------------------------------------------------------------------------

function pollActor(string|int $id = '717982dd-6ff5-72fd-8e4c-2d9ceb205148'): Actor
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
function pollChannel(array $memberIds = ['717982dd-6ff5-72fd-8e4c-2d9ceb205148']): Channel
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

/**
 * Send a message carrying a single chatom.poll extension node and return it. The
 * node `data` is the POLL CONFIG (question/options/allowMultiselect) — the frozen
 * source of the option allowlist; the instance child row holds only the aggregate.
 *
 * @param  array<int, array{id: string, label: string}>  $options
 */
function sendPollMessage(
    Channel $channel,
    Actor $sender,
    string $instanceId = 'poll-1',
    bool $allowMultiselect = false,
    array $options = [
        ['id' => 'A', 'label' => 'Apple'],
        ['id' => 'B', 'label' => 'Banana'],
    ],
    string $question = 'Pick a fruit',
): Message {
    $sent = app(Messages::class)->send(new SendMessage(
        channel: ChannelId::from((string) $channel->getKey()),
        sender: ActorRef::of('user', $sender->getChatomId()),
        content: MessageDocument::fromArray([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'extension',
                    'attrs' => [
                        'ext' => PollServiceProvider::SLUG,
                        'instanceId' => $instanceId,
                        'version' => 1,
                        'fallbackText' => '[poll] '.$question,
                        'data' => [
                            'question' => $question,
                            'options' => $options,
                            'allowMultiselect' => $allowMultiselect,
                        ],
                    ],
                ],
            ],
        ]),
    ))->message;

    return Message::query()->findOrFail($sent->id->value);
}

/**
 * A spy BroadcastDriver registered as 'spy' on the singleton ChatManager, recording
 * every toChannel() call (event + payload) for assertion.
 */
function registerPollBroadcastSpy(): stdClass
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
function pollCallsFor(stdClass $spy, string $event): array
{
    app(DeliveryRelay::class)->processSpace(SpaceId::from('default'), 100, allOrigins: true);

    return array_values(array_filter(
        $spy->channelCalls,
        static fn (array $call): bool => $call['event'] === 'chatom.'.$event,
    ));
}

/**
 * POST a vote action to the extension endpoint as the given actor.
 *
 * @param  string|array<int, string>  $value  the chosen option id(s)
 */
function postVote(Message $message, string $instanceId, string|array $value, string $actor, string $idempotencyKey = 'k1'): TestResponse
{
    return test()->postJson(
        route('chatom.nodes.actions', ['message' => $message->getKey(), 'instance' => $instanceId]),
        ['action_id' => 'vote', 'value' => $value, 'idempotency_key' => $idempotencyKey],
        ['X-Chatom-Actor' => $actor],
    );
}

/**
 * The freshly stored aggregate for an instance id, without importing poll models.
 *
 * @return array{tallies: array<string, int>, totalVotes: int}
 */
function pollData(string $instanceId = 'poll-1'): array
{
    return json_decode((string) DB::table('chatom_polls')->where('instance_id', $instanceId)->value('data'), true, flags: JSON_THROW_ON_ERROR);
}

// ===========================================================================
// 1. Vote single-select happy — tally advances, projection + AGGREGATE broadcast
// ===========================================================================

it('tallies a single-select vote and fans the aggregate broadcast once', function (): void {
    $sender = pollActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = pollChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
    $message = sendPollMessage($channel, $sender);

    postVote($message, 'poll-1', 'A', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertOk()
        // the REST body is the actor's PROJECTED state: aggregate + this actor's own ballot
        ->assertJsonPath('data.instanceId', 'poll-1')
        ->assertJsonPath('data.tallies.A', 1)
        ->assertJsonPath('data.tallies.B', 0)
        ->assertJsonPath('data.totalVotes', 1)
        ->assertJsonPath('data.voted', 'A');

    // The child row `data` is the AGGREGATE only — { tallies, totalVotes }, no voted.
    expect(pollData())
        ->toBe(['tallies' => ['A' => 1, 'B' => 0], 'totalVotes' => 1])
        ->and(DB::table('chatom_poll_votes')->where('actor_id', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->count())->toBe(1);

    // Exactly one extension.updated, carrying ONLY the aggregate (no per-viewer voted).
    $calls = pollCallsFor($this->spy, 'extension.updated');

    expect($calls)->toHaveCount(1)
        ->and($calls[0]['channelId'])->toBe((string) $channel->getKey())
        ->and($calls[0]['payload']['data']['data'])->toBe(['tallies' => ['A' => 1, 'B' => 0], 'totalVotes' => 1])
        ->and($calls[0]['payload']['data'])->not->toHaveKey('voted')
        ->and($calls[0]['payload']['data']['type'])->toBe('chatom.poll');
});

// ===========================================================================
// 2. Vote multiselect happy — voting A then B leaves both ballots, voted is a list
// ===========================================================================

it('tallies multiselect votes and projects voted as the list of chosen options', function (): void {
    $sender = pollActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = pollChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
    $message = sendPollMessage($channel, $sender, allowMultiselect: true);

    postVote($message, 'poll-1', 'A', '717982dd-6ff5-72fd-8e4c-2d9ceb205148', idempotencyKey: 'k-a')
        ->assertOk()
        ->assertJsonPath('data.voted', ['A']);

    postVote($message, 'poll-1', 'B', '717982dd-6ff5-72fd-8e4c-2d9ceb205148', idempotencyKey: 'k-b')
        ->assertOk()
        ->assertJsonPath('data.tallies.A', 1)
        ->assertJsonPath('data.tallies.B', 1)
        ->assertJsonPath('data.totalVotes', 2)
        ->assertJsonPath('data.voted', ['A', 'B']);

    expect(pollData())
        ->toBe(['tallies' => ['A' => 1, 'B' => 1], 'totalVotes' => 2])
        ->and(DB::table('chatom_poll_votes')->where('actor_id', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->count())->toBe(2)
        // two genuine transitions -> two broadcasts.
        ->and(pollCallsFor($this->spy, 'extension.updated'))->toHaveCount(2);
});

// ===========================================================================
// 3. Re-vote single-select same option -> no-op, NO second extension.updated
// ===========================================================================

it('treats a re-vote of the same single-select option as a no-op with no second event', function (): void {
    $sender = pollActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = pollChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
    $message = sendPollMessage($channel, $sender);

    postVote($message, 'poll-1', 'A', '717982dd-6ff5-72fd-8e4c-2d9ceb205148', idempotencyKey: 'k1')
        ->assertOk()
        ->assertJsonPath('data.tallies.A', 1);

    $before = pollData();

    // A NEW idempotency key (so the service guard does not short-circuit) re-voting
    // the SAME option: the recomputed aggregate is identical, wasChanged() is false,
    // so NO second extension.updated fans out.
    postVote($message, 'poll-1', 'A', '717982dd-6ff5-72fd-8e4c-2d9ceb205148', idempotencyKey: 'k2')
        ->assertOk()
        ->assertJsonPath('data.tallies.A', 1)
        ->assertJsonPath('data.totalVotes', 1)
        ->assertJsonPath('data.voted', 'A');

    expect(pollData())->toBe($before)
        ->and(DB::table('chatom_poll_votes')->where('actor_id', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->count())->toBe(1)
        ->and(pollCallsFor($this->spy, 'extension.updated'))->toHaveCount(1);
});

// ===========================================================================
// 4. Re-vote multiselect -> toggle OFF (removes the ballot, decrements the tally)
// ===========================================================================

it('toggles a multiselect ballot off when the same option is voted again', function (): void {
    $sender = pollActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = pollChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
    $message = sendPollMessage($channel, $sender, allowMultiselect: true);

    postVote($message, 'poll-1', 'A', '717982dd-6ff5-72fd-8e4c-2d9ceb205148', idempotencyKey: 'on')
        ->assertOk()
        ->assertJsonPath('data.tallies.A', 1)
        ->assertJsonPath('data.voted', ['A']);

    // Voting A again TOGGLES it off: the ballot is removed, the tally decremented,
    // voted no longer contains A.
    postVote($message, 'poll-1', 'A', '717982dd-6ff5-72fd-8e4c-2d9ceb205148', idempotencyKey: 'off')
        ->assertOk()
        ->assertJsonPath('data.tallies.A', 0)
        ->assertJsonPath('data.totalVotes', 0)
        ->assertJsonPath('data.voted', null);

    expect(pollData())
        ->toBe(['tallies' => ['A' => 0, 'B' => 0], 'totalVotes' => 0])
        ->and(DB::table('chatom_poll_votes')->where('actor_id', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->count())->toBe(0)
        // two real transitions (add then remove) -> two broadcasts.
        ->and(pollCallsFor($this->spy, 'extension.updated'))->toHaveCount(2);
});

// ===========================================================================
// 5. Change option single-select — vote A then B replaces the ballot
// ===========================================================================

it('replaces the single-select ballot when the actor switches options', function (): void {
    $sender = pollActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = pollChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
    $message = sendPollMessage($channel, $sender);

    postVote($message, 'poll-1', 'A', '717982dd-6ff5-72fd-8e4c-2d9ceb205148', idempotencyKey: 'first')
        ->assertOk()
        ->assertJsonPath('data.voted', 'A');

    // Switching to B: the prior A ballot is cleared, B is recorded — A tally 0, B 1.
    postVote($message, 'poll-1', 'B', '717982dd-6ff5-72fd-8e4c-2d9ceb205148', idempotencyKey: 'second')
        ->assertOk()
        ->assertJsonPath('data.tallies.A', 0)
        ->assertJsonPath('data.tallies.B', 1)
        ->assertJsonPath('data.totalVotes', 1)
        ->assertJsonPath('data.voted', 'B');

    expect(pollData())
        ->toBe(['tallies' => ['A' => 0, 'B' => 1], 'totalVotes' => 1])
        // exactly ONE vote row for the actor (the ballot was replaced, not appended).
        ->and(DB::table('chatom_poll_votes')->where('actor_id', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->count())->toBe(1)
        ->and(DB::table('chatom_poll_votes')->where('actor_id', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->value('option_id'))->toBe('B');
});

// ===========================================================================
// 6. Tally recompute across users — distinct actors aggregate correctly
// ===========================================================================

it('aggregates tallies across several distinct voters', function (): void {
    $sender = pollActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = pollChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148', 'dc8f4435-2c64-e562-95f3-3e636b555252', '87d7fb39-42de-bc5c-1a11-682f600495ee']);
    $message = sendPollMessage($channel, $sender);

    postVote($message, 'poll-1', 'A', '717982dd-6ff5-72fd-8e4c-2d9ceb205148', idempotencyKey: 'u1')->assertOk();
    postVote($message, 'poll-1', 'A', 'dc8f4435-2c64-e562-95f3-3e636b555252', idempotencyKey: 'u2')->assertOk();

    postVote($message, 'poll-1', 'B', '87d7fb39-42de-bc5c-1a11-682f600495ee', idempotencyKey: 'u3')
        ->assertOk()
        // member-3's own projection sees the shared aggregate + their own ballot.
        ->assertJsonPath('data.tallies.A', 2)
        ->assertJsonPath('data.tallies.B', 1)
        ->assertJsonPath('data.totalVotes', 3)
        ->assertJsonPath('data.voted', 'B');

    expect(pollData())
        ->toBe(['tallies' => ['A' => 2, 'B' => 1], 'totalVotes' => 3])
        ->and(DB::table('chatom_poll_votes')->count())->toBe(3)
        // three genuine transitions -> three broadcasts.
        ->and(pollCallsFor($this->spy, 'extension.updated'))->toHaveCount(3);
});

// ===========================================================================
// 7. Validation — unknown optionId 422; multi-value on a single-select poll 422
// ===========================================================================

it('rejects a vote for an unknown option with a 422', function (): void {
    $sender = pollActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = pollChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
    $message = sendPollMessage($channel, $sender);

    postVote($message, 'poll-1', 'Z', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertStatus(422)
        ->assertJsonFragment(['pointer' => '#/value', 'detail' => 'Unknown poll option [Z].']);

    // No ballot was cast and the aggregate stayed untouched.
    expect(DB::table('chatom_poll_votes')->count())->toBe(0)
        ->and(pollCallsFor($this->spy, 'extension.updated'))->toBe([]);
});

it('rejects a multi-value vote on a single-select poll with a 422', function (): void {
    $sender = pollActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = pollChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
    $message = sendPollMessage($channel, $sender);

    postVote($message, 'poll-1', ['A', 'B'], '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertStatus(422)
        ->assertJsonFragment(['pointer' => '#/value', 'detail' => 'This poll accepts a single option per vote.']);

    expect(DB::table('chatom_poll_votes')->count())->toBe(0)
        ->and(pollCallsFor($this->spy, 'extension.updated'))->toBe([]);
});

it('rejects an empty vote with the documented message and leaves ballots aggregate and broadcasts untouched', function (string|array $value): void {
    $sender = pollActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = pollChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
    $message = sendPollMessage($channel, $sender);
    $before = pollData();

    postVote($message, 'poll-1', $value, '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertUnprocessable()
        ->assertJsonFragment(['pointer' => '#/value', 'detail' => 'A vote must name at least one poll option.']);

    expect(DB::table('chatom_poll_votes')->count())->toBe(0)
        ->and(pollData())->toBe($before)
        ->and(pollCallsFor($this->spy, 'extension.updated'))->toBe([]);
})->with(['empty string' => [''], 'empty list' => [[]]]);

// ===========================================================================
// 10. DOCUMENTED LIMITATION (// TODO(per-viewer-projection)) — a FRESH read of the
// stored poll state surfaces ONLY the shared aggregate { tallies, totalVotes }; the
// per-viewer `voted` bit is NOT yet projected onto the read surface (it rides the
// vote REST response alone). This test PINS the current boundary so the day a
// per-viewer projection is added, it fails loudly and is updated deliberately.
// ===========================================================================

it('does NOT yet surface a per-viewer voted on a fresh read — only the aggregate (per-viewer-projection boundary)', function (): void {
    $sender = pollActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = pollChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148', 'dc8f4435-2c64-e562-95f3-3e636b555252']);
    $message = sendPollMessage($channel, $sender);

    // member-1 votes A. The stored aggregate that any OTHER viewer (member-2) reads
    // back is { tallies, totalVotes } only — it carries NO `voted` projection, because
    // `voted` is a per-actor REST-response bit, never baked into the shared row.
    postVote($message, 'poll-1', 'A', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertOk();

    $stored = pollData();

    expect(array_keys($stored))->toBe(['tallies', 'totalVotes'])
        ->and($stored)->not->toHaveKey('voted');

    // The same is true of the broadcast every other viewer receives: aggregate only,
    // so a non-voting viewer (member-2) is given NO per-viewer voted on a fresh read.
    $payload = pollCallsFor($this->spy, 'extension.updated')[0]['payload'];

    expect($payload['data'])->not->toHaveKey('voted');
});
