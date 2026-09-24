<?php

declare(strict_types=1);

use Chatom\Content\ChatomDocument;
use Chatom\Contracts\Chatable;
use Chatom\Contracts\Extensions\ProvidesViewerProjection;
use Chatom\Contracts\UserResolver;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Enums\Members\MemberRole;
use Chatom\Forum\Models\Panel\ForumChannel;
use Chatom\Forum\Models\Panel\ForumMember;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Members\ChannelMember;
use Chatom\Models\Messages\Message;
use Chatom\Models\Reactions\Reaction;
use Chatom\Poll\Handlers\PollHandler;
use Chatom\Poll\Models\PollVote;
use Chatom\Poll\PollServiceProvider;
use Chatom\Services\Members\ReadReceiptService;
use Chatom\Services\Messages\MessageService;
use Chatom\Services\Viewer\ViewerProjection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * Slice core-1 (per-viewer projection READ-path hook, plan OQ#4). Drives the
 * generalized read path end-to-end: GET channel history (chatom.messages.index) and
 * GET /forum/topics/{slug} now nest a viewer-scoped `viewer_state` per message —
 * own_reactions for the acting viewer plus, where a chatom.poll node is present, the
 * viewer's own { voted, option_ids } — computed at READ time with BATCHED queries,
 * never written to canonical storage, correct per distinct viewer, no cross-viewer
 * leakage. PollHandler::projectForViewer is the worked-example contract impl; the
 * ViewerProjection service is the batched hook both controllers invoke.
 *
 * Actor wiring mirrors the poll/forum suites: a header-driven UserResolver resolves
 * the acting Chatable from X-Chatom-Actor, so each case can read AS a concrete viewer.
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('chatom.drivers.broadcast', 'null');

    $resolver = new class implements UserResolver
    {
        public function resolveFromRequest(Request $request): ?Chatable
        {
            $id = $request->header('X-Chatom-Actor');

            return $id === null || $id === '' ? null : vpActor($id);
        }

        public function resolveById(string|int $id): ?Chatable
        {
            return vpActor($id);
        }
    };

    config()->set('chatom.user.resolver', $resolver::class);
    app()->instance($resolver::class, $resolver);
});

// ---------------------------------------------------------------------------
// Fixtures
// ---------------------------------------------------------------------------

function vpActor(string|int $id): Chatable
{
    return new class($id) implements Chatable
    {
        public function __construct(private readonly string|int $id) {}

        public function getChatomId(): string|int
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return 'Viewer '.$this->id;
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

/**
 * A messaging channel with an active Member membership for every given user id.
 *
 * @param  array<int, string>  $memberIds
 */
function vpChannel(array $memberIds): Channel
{
    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by' => $memberIds[0] ?? 'ee243325-9b0f-e399-b40e-81d2c98a38b6',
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

function vpService(): MessageService
{
    return app(MessageService::class);
}

/**
 * Send a plain message (no extension node) in the channel.
 */
function vpPlainMessage(Channel $channel, Chatable $sender, string $body = 'plain post'): Message
{
    return vpService()->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: $body,
    ));
}

/**
 * Send a message carrying a single chatom.poll node and return it.
 *
 * @param  array<int, array{id: string, label: string}>  $options
 */
function vpPollMessage(
    Channel $channel,
    Chatable $sender,
    string $instanceId = 'poll-1',
    bool $allowMultiselect = false,
    array $options = [
        ['id' => 'A', 'label' => 'Apple'],
        ['id' => 'B', 'label' => 'Banana'],
    ],
    ?string $panel = null,
): Message {
    return vpService()->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        panel: $panel,
        content: ChatomDocument::fromArray([
            'type' => 'doc',
            'content' => [[
                'type' => 'extension',
                'attrs' => [
                    'ext' => PollServiceProvider::SLUG,
                    'instanceId' => $instanceId,
                    'version' => 1,
                    'fallbackText' => '[poll]',
                    'data' => [
                        'question' => 'Pick',
                        'options' => $options,
                        'allowMultiselect' => $allowMultiselect,
                    ],
                ],
            ]],
        ]),
    ));
}

/**
 * Cast a vote for the actor on the poll instance via the real extension action
 * endpoint (the only write path; viewer_state must then surface on READ).
 *
 * @param  string|array<int, string>  $value
 */
function vpVote(Message $message, string $instanceId, string|array $value, string $actor, string $key, ?string $panel = null): TestResponse
{
    $payload = ['action_id' => 'vote', 'value' => $value, 'idempotency_key' => $key];

    if ($panel !== null) {
        $payload['panel'] = $panel;
    }

    return test()->postJson(
        route('chatom.extensions.actions', ['message' => $message->getKey(), 'instance' => $instanceId]),
        $payload,
        ['X-Chatom-Actor' => $actor],
    );
}

/**
 * GET channel history as a viewer.
 */
function vpHistory(Channel $channel, string $actor, string $query = ''): TestResponse
{
    return test()->getJson(
        route('chatom.messages.index', ['channel' => $channel->getKey()]).$query,
        ['X-Chatom-Actor' => $actor],
    );
}

/**
 * Plant a member's read cursor deterministically for a given moment. The overlay
 * derives `read` from last_read_position (countUnread's reference), so we resolve the
 * cursor the way a real markRead would: the latest channel message at or before
 * $readAt sets both last_read_message_id and last_read_position. Null $readAt clears
 * the mark (a never-read member).
 */
function vpSetCursor(Channel $channel, string $userId, ?Carbon $readAt): void
{
    $member = ChannelMember::query()
        ->where('channel_id', $channel->getKey())
        ->where('user_id', $userId)
        ->firstOrFail();

    $cursorMessageId = null;
    $cursorPosition = null;

    if ($readAt !== null) {
        $cursor = Message::query()
            ->where('channel_id', $channel->getKey())
            ->where('created_at', '<=', $readAt)
            ->orderByDesc('position')
            ->orderByDesc((new Message)->getKeyName())
            ->first();

        if ($cursor instanceof Message) {
            $cursorMessageId = $cursor->getKey();
            $cursorPosition = (int) $cursor->getAttribute('position');
        }
    }

    $member->forceFill([
        'last_read_message_id' => $cursorMessageId,
        'last_read_position' => $cursorPosition,
        'last_read_at' => $readAt,
    ])->save();
}

/**
 * Send a plain message with an explicit created_at so a page carries messages at
 * distinct, orderable moments the cursor can straddle.
 */
function vpMessageAt(Channel $channel, Chatable $sender, Carbon $at, string $body = 'post'): Message
{
    Carbon::setTestNow($at);

    $message = vpPlainMessage($channel, $sender, body: $body);

    Carbon::setTestNow();

    return $message;
}

/**
 * The history `data` entry for a message id.
 *
 * @return array<string, mixed>|null
 */
function vpEntry(TestResponse $response, string $messageId): ?array
{
    foreach ((array) $response->json('data') as $entry) {
        if ((string) ($entry['id'] ?? '') === $messageId) {
            return $entry;
        }
    }

    return null;
}

// ===========================================================================
// AC1 — PollHandler implements ProvidesViewerProjection with a BATCHED query
// ===========================================================================

it('declares PollHandler as a ProvidesViewerProjection capability', function (): void {
    expect(is_a(PollHandler::class, ProvidesViewerProjection::class, allow_string: true))->toBeTrue();
});

it('projects poll viewer-state for many instances in ONE batched query (no per-instance N+1)', function (): void {
    $sender = vpActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = vpChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);

    // Three distinct poll instances (each on its own message), the viewer votes on each.
    $pairs = [];
    foreach (['p-1', 'p-2', 'p-3'] as $i => $instanceId) {
        $message = vpPollMessage($channel, $sender, instanceId: $instanceId);
        vpVote($message, $instanceId, 'A', '717982dd-6ff5-72fd-8e4c-2d9ceb205148', key: "k-{$i}")->assertOk();
        $pairs[] = ['messageId' => (string) $message->getKey(), 'instanceId' => $instanceId];
    }

    $handler = app(PollHandler::class);

    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    $projection = $handler->projectForViewer('717982dd-6ff5-72fd-8e4c-2d9ceb205148', $pairs);

    // O(1) in the number of instances: one batched join, not one query per poll. The
    // map is keyed by message id then instance id (a node id is unique only per message).
    expect($queries)->toBe(1)
        ->and($projection)->toHaveKeys([$pairs[0]['messageId'], $pairs[1]['messageId'], $pairs[2]['messageId']])
        ->and($projection[$pairs[0]['messageId']]['p-1'])->toBe(['voted' => true, 'option_ids' => ['A']]);
});

it('omits an instance the viewer never voted on from the projection (sparse map)', function (): void {
    $sender = vpActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = vpChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);

    $voted = vpPollMessage($channel, $sender, instanceId: 'voted-poll');
    $untouched = vpPollMessage($channel, $sender, instanceId: 'untouched-poll');

    vpVote($voted, 'voted-poll', 'A', '717982dd-6ff5-72fd-8e4c-2d9ceb205148', key: 'k1')->assertOk();

    $projection = app(PollHandler::class)->projectForViewer('717982dd-6ff5-72fd-8e4c-2d9ceb205148', [
        ['messageId' => (string) $voted->getKey(), 'instanceId' => 'voted-poll'],
        ['messageId' => (string) $untouched->getKey(), 'instanceId' => 'untouched-poll'],
    ]);

    expect($projection)->toHaveKey((string) $voted->getKey())
        ->and($projection)->not->toHaveKey((string) $untouched->getKey());
});

it('keys projection by (message, instance) so a shared instance_id never crosses messages (regression)', function (): void {
    $sender = vpActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = vpChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);

    // Two messages REUSING the same document-node instance_id — it is unique only
    // within a message (the child-row key is (message_id, instance_id)).
    $first = vpPollMessage($channel, $sender, instanceId: 'dup');
    $second = vpPollMessage($channel, $sender, instanceId: 'dup');

    // The viewer votes ONLY on the first message's poll.
    vpVote($first, 'dup', 'A', '717982dd-6ff5-72fd-8e4c-2d9ceb205148', key: 'k1')->assertOk();

    $projection = app(PollHandler::class)->projectForViewer('717982dd-6ff5-72fd-8e4c-2d9ceb205148', [
        ['messageId' => (string) $first->getKey(), 'instanceId' => 'dup'],
        ['messageId' => (string) $second->getKey(), 'instanceId' => 'dup'],
    ]);

    // The vote belongs to the first message only; the second must NOT inherit it.
    expect($projection[(string) $first->getKey()]['dup'])->toBe(['voted' => true, 'option_ids' => ['A']])
        ->and($projection)->not->toHaveKey((string) $second->getKey());
});

it('returns an empty projection for a blank viewer or an empty id set', function (): void {
    $handler = app(PollHandler::class);

    expect($handler->projectForViewer('', ['p-1']))->toBe([])
        ->and($handler->projectForViewer('717982dd-6ff5-72fd-8e4c-2d9ceb205148', []))->toBe([]);
});

// ===========================================================================
// AC2 — GET history nests viewer_state: own_reactions + poll voted/option_ids
// ===========================================================================

it('nests own_reactions for the acting viewer on GET history', function (): void {
    $sender = vpActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = vpChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
    $message = vpPlainMessage($channel, $sender);

    Reaction::query()->create([
        'message_id' => $message->getKey(),
        'user_id' => '717982dd-6ff5-72fd-8e4c-2d9ceb205148',
        'emoji' => '👍',
    ]);

    $response = vpHistory($channel, '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertOk();
    $entry = vpEntry($response, (string) $message->getKey());

    expect($entry)->not->toBeNull()
        ->and($entry['viewer_state']['own_reactions'])->toBe(['👍']);
});

it('nests poll voted/option_ids for the acting viewer on GET history', function (): void {
    $sender = vpActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = vpChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
    $message = vpPollMessage($channel, $sender);

    vpVote($message, 'poll-1', 'A', '717982dd-6ff5-72fd-8e4c-2d9ceb205148', key: 'k1')->assertOk();

    $response = vpHistory($channel, '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertOk();
    $entry = vpEntry($response, (string) $message->getKey());

    expect($entry)->not->toBeNull()
        ->and($entry['viewer_state']['poll']['poll-1'])
        ->toBe(['voted' => true, 'option_ids' => ['A']]);
});

it('nests both own_reactions and poll state on the same message', function (): void {
    $sender = vpActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = vpChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
    $message = vpPollMessage($channel, $sender);

    Reaction::query()->create([
        'message_id' => $message->getKey(),
        'user_id' => '717982dd-6ff5-72fd-8e4c-2d9ceb205148',
        'emoji' => '🔥',
    ]);
    vpVote($message, 'poll-1', 'A', '717982dd-6ff5-72fd-8e4c-2d9ceb205148', key: 'k1')->assertOk();

    $entry = vpEntry(vpHistory($channel, '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertOk(), (string) $message->getKey());

    expect($entry['viewer_state']['own_reactions'])->toBe(['🔥'])
        ->and($entry['viewer_state']['poll']['poll-1']['voted'])->toBeTrue();
});

it('omits own_reactions and poll state when the viewer has no reactions and no votes', function (): void {
    $sender = vpActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = vpChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
    $message = vpPollMessage($channel, $sender);

    // member-1 has not voted and not reacted: those blocks are omitted. viewer_state
    // is NOT null because, as a member, they always carry the capabilities overlay
    // (slice 4: can_edit/can_delete derived at read time from the grant matrix).
    $entry = vpEntry(vpHistory($channel, '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertOk(), (string) $message->getKey());

    expect($entry['viewer_state'] ?? [])->not->toHaveKey('own_reactions')
        ->and($entry['viewer_state'] ?? [])->not->toHaveKey('poll')
        ->and($entry['viewer_state']['capabilities'])->toBeArray();
});

// ===========================================================================
// AC3 — per-distinct-viewer correctness + no cross-viewer leakage
// ===========================================================================

it('shows each distinct viewer ONLY their own poll vote (no cross-viewer leak)', function (): void {
    $sender = vpActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = vpChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148', 'dc8f4435-2c64-e562-95f3-3e636b555252']);
    $message = vpPollMessage($channel, $sender);

    vpVote($message, 'poll-1', 'A', '717982dd-6ff5-72fd-8e4c-2d9ceb205148', key: 'a')->assertOk();
    vpVote($message, 'poll-1', 'B', 'dc8f4435-2c64-e562-95f3-3e636b555252', key: 'b')->assertOk();

    $aEntry = vpEntry(vpHistory($channel, '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertOk(), (string) $message->getKey());
    $bEntry = vpEntry(vpHistory($channel, 'dc8f4435-2c64-e562-95f3-3e636b555252')->assertOk(), (string) $message->getKey());

    // Viewer A sees A's ballot, viewer B sees B's — never the other's.
    expect($aEntry['viewer_state']['poll']['poll-1']['option_ids'])->toBe(['A'])
        ->and($bEntry['viewer_state']['poll']['poll-1']['option_ids'])->toBe(['B']);
});

it('shows each distinct viewer ONLY their own reactions', function (): void {
    $sender = vpActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = vpChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148', 'dc8f4435-2c64-e562-95f3-3e636b555252']);
    $message = vpPlainMessage($channel, $sender);

    Reaction::query()->create(['message_id' => $message->getKey(), 'user_id' => '717982dd-6ff5-72fd-8e4c-2d9ceb205148', 'emoji' => '👍']);
    Reaction::query()->create(['message_id' => $message->getKey(), 'user_id' => 'dc8f4435-2c64-e562-95f3-3e636b555252', 'emoji' => '😀']);

    $aEntry = vpEntry(vpHistory($channel, '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertOk(), (string) $message->getKey());
    $bEntry = vpEntry(vpHistory($channel, 'dc8f4435-2c64-e562-95f3-3e636b555252')->assertOk(), (string) $message->getKey());

    expect($aEntry['viewer_state']['own_reactions'])->toBe(['👍'])
        ->and($bEntry['viewer_state']['own_reactions'])->toBe(['😀']);
});

it('shows a non-voting viewer no poll viewer_state while the shared tally stays intact', function (): void {
    $sender = vpActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = vpChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148', 'dc8f4435-2c64-e562-95f3-3e636b555252']);
    $message = vpPollMessage($channel, $sender);

    vpVote($message, 'poll-1', 'A', '717982dd-6ff5-72fd-8e4c-2d9ceb205148', key: 'a')->assertOk();

    // member-2 never voted: no poll viewer_state for this message (slice 3 adds only
    // the per-message `read` overlay, false for a member who has not read another's post)...
    $entry = vpEntry(vpHistory($channel, 'dc8f4435-2c64-e562-95f3-3e636b555252')->assertOk(), (string) $message->getKey());

    expect($entry['viewer_state'])->not->toHaveKey('poll')
        ->and($entry['viewer_state']['read'])->toBeFalse();

    // ...yet the SHARED aggregate (extensions[] data) is unchanged and visible to all.
    $shared = collect($entry['extensions'])->firstWhere('instanceId', 'poll-1');

    expect($shared['data']['tallies']['A'])->toBe(1)
        ->and($shared['data']['totalVotes'])->toBe(1);
});

// ===========================================================================
// AC3 — viewer_state is READ-time only, never written to canonical storage
// ===========================================================================

it('never persists viewer_state to the poll instance row (canonical data stays the aggregate)', function (): void {
    $sender = vpActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = vpChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
    $message = vpPollMessage($channel, $sender);

    vpVote($message, 'poll-1', 'A', '717982dd-6ff5-72fd-8e4c-2d9ceb205148', key: 'k1')->assertOk();

    vpHistory($channel, '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertOk();

    $stored = DB::table('chatom_poll_extensions')->where('instance_id', 'poll-1')->value('data');
    $data = json_decode((string) $stored, true);

    // The stored instance `data` carries ONLY the shared aggregate; no `voted` leaked.
    expect(array_keys($data))->toBe(['tallies', 'totalVotes'])
        ->and($data)->not->toHaveKey('voted')
        ->and($data)->not->toHaveKey('option_ids');
});

// ===========================================================================
// AC3 — batched queries: viewer_state cost does NOT scale per-message/per-instance
// ===========================================================================

it('computes viewer_state with batched queries that do not scale per message', function (): void {
    $sender = vpActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = vpChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);

    // Five messages, each its OWN poll instance, the viewer votes on each + reacts.
    $messages = [];
    foreach (range(1, 5) as $i) {
        $instanceId = "poll-{$i}";
        $message = vpPollMessage($channel, $sender, instanceId: $instanceId);
        Reaction::query()->create(['message_id' => $message->getKey(), 'user_id' => '717982dd-6ff5-72fd-8e4c-2d9ceb205148', 'emoji' => '👍']);
        vpVote($message, $instanceId, 'A', '717982dd-6ff5-72fd-8e4c-2d9ceb205148', key: "k-{$i}")->assertOk();
        $messages[] = $message;
    }

    // Isolate ONLY the viewer-projection cost: build the same page and run the hook.
    /** @var ViewerProjection $hook */
    $hook = app(ViewerProjection::class);

    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    $state = $hook->forPage($messages, vpActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148'), 'default');

    // One own_reactions query + one poll batch query for the whole page = 2.
    // Crucially it does NOT grow with the 5 messages / 5 instances.
    expect($queries)->toBe(2)
        ->and($state)->toHaveCount(5);

    // And the result is still correct for every message.
    foreach ($messages as $i => $message) {
        $messageId = (string) $message->getKey();
        expect($state[$messageId]['own_reactions'])->toBe(['👍'])
            ->and($state[$messageId]['poll']['poll-'.($i + 1)]['voted'])->toBeTrue();
    }
});

it('keeps the GET history query count flat as the page grows (no per-message N+1)', function (): void {
    $sender = vpActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = vpChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);

    // Small page (2 reacted+voted poll messages).
    foreach (['s-1', 's-2'] as $i => $instanceId) {
        $m = vpPollMessage($channel, $sender, instanceId: $instanceId);
        Reaction::query()->create(['message_id' => $m->getKey(), 'user_id' => '717982dd-6ff5-72fd-8e4c-2d9ceb205148', 'emoji' => '👍']);
        vpVote($m, $instanceId, 'A', '717982dd-6ff5-72fd-8e4c-2d9ceb205148', key: "s{$i}")->assertOk();
    }

    $small = vpCountHistoryQueries($channel, '717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    // Grow the channel to a larger page (5 more poll messages, all reacted+voted).
    foreach (['b-1', 'b-2', 'b-3', 'b-4', 'b-5'] as $i => $instanceId) {
        $m = vpPollMessage($channel, $sender, instanceId: $instanceId);
        Reaction::query()->create(['message_id' => $m->getKey(), 'user_id' => '717982dd-6ff5-72fd-8e4c-2d9ceb205148', 'emoji' => '👍']);
        vpVote($m, $instanceId, 'A', '717982dd-6ff5-72fd-8e4c-2d9ceb205148', key: "b{$i}")->assertOk();
    }

    $large = vpCountHistoryQueries($channel, '717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    // The viewer-projection concern adds a constant overhead; the GET query count
    // must NOT grow proportionally to the 3.5x larger page.
    expect($large)->toBe($small);
});

/**
 * Count the DB queries a single GET history request issues for the given viewer.
 */
function vpCountHistoryQueries(Channel $channel, string $actor): int
{
    $queries = 0;
    $listener = function () use (&$queries): void {
        $queries++;
    };

    DB::listen($listener);
    vpHistory($channel, $actor)->assertOk();

    return $queries;
}

// ===========================================================================
// AC2 (forum) — GET /forum/topics/{slug} nests viewer_state on its posts
// ===========================================================================

it('nests the acting viewer poll voted/option_ids on GET forum topic posts (OQ#4 on the forum read path)', function (): void {
    // Open a topic, then post a poll message into its channel and vote on it.
    $created = test()->postJson(
        route('chatom.forum.topics.store'),
        ['title' => 'Poll Topic', 'body' => 'first post'],
        ['X-Chatom-Actor' => '25f2b827-1f7f-fa7e-5a33-96421f54155f'],
    )->assertCreated();

    $slug = $created->json('data.slug');
    $channelId = $created->json('data.channel_id');
    // The topic channel lives on the FORUM panel (forum_channels), so resolve and post
    // on the forum panel — the poll message and its vote stay in the isolated schema.
    $channel = ForumChannel::query()->findOrFail($channelId);

    // Past the forum_topic 5s slow-mode floor so the poll post is not rate-limited.
    Carbon::setTestNow(now()->addSeconds(10));

    $pollMessage = vpPollMessage($channel, vpActor('25f2b827-1f7f-fa7e-5a33-96421f54155f'), instanceId: 'forum-poll', panel: 'forum');
    vpVote($pollMessage, 'forum-poll', 'B', '25f2b827-1f7f-fa7e-5a33-96421f54155f', key: 'fk', panel: 'forum')->assertOk();

    $response = test()->getJson(
        route('chatom.forum.topics.show', ['slug' => $slug]),
        ['X-Chatom-Actor' => '25f2b827-1f7f-fa7e-5a33-96421f54155f'],
    )->assertOk();

    $post = collect($response->json('posts.data'))
        ->firstWhere('id', (string) $pollMessage->getKey());

    Carbon::setTestNow();

    expect($post)->not->toBeNull()
        ->and($post['viewer_state']['poll']['forum-poll'])
        ->toBe(['voted' => true, 'option_ids' => ['B']]);
});

it('shows a forum reader NO foreign viewer_state (per-distinct-viewer on the forum path)', function (): void {
    // Two members on the topic channel; each votes a different option.
    $created = test()->postJson(
        route('chatom.forum.topics.store'),
        ['title' => 'Shared Poll Topic', 'body' => 'first post'],
        ['X-Chatom-Actor' => '25f2b827-1f7f-fa7e-5a33-96421f54155f'],
    )->assertCreated();

    $slug = $created->json('data.slug');
    // The topic channel lives on the FORUM panel (forum_channels).
    $channel = ForumChannel::query()->findOrFail($created->json('data.channel_id'));

    // Past the forum_topic 5s slow-mode floor so the poll post is not rate-limited.
    Carbon::setTestNow(now()->addSeconds(10));

    // Seat a second reader on the topic channel's FORUM panel roster (forum_members)
    // so they may view it — membership reads against the channel's panel.
    ForumMember::query()->create([
        'channel_id' => $channel->getKey(),
        'user_id' => 'dc131bc5-6fc2-6141-5d26-6c7270631024',
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    $pollMessage = vpPollMessage($channel, vpActor('25f2b827-1f7f-fa7e-5a33-96421f54155f'), instanceId: 'shared-poll', panel: 'forum');
    vpVote($pollMessage, 'shared-poll', 'A', '25f2b827-1f7f-fa7e-5a33-96421f54155f', key: 'o', panel: 'forum')->assertOk();

    // reader-2 has NOT voted: their forum read carries no poll viewer_state.
    $response = test()->getJson(
        route('chatom.forum.topics.show', ['slug' => $slug]),
        ['X-Chatom-Actor' => 'dc131bc5-6fc2-6141-5d26-6c7270631024'],
    )->assertOk();

    $post = collect($response->json('posts.data'))
        ->firstWhere('id', (string) $pollMessage->getKey());

    Carbon::setTestNow();

    // reader-2 never voted, so NO poll viewer_state (and no own_reactions/vote) leaks
    // to them — the per-distinct-viewer contract. Their viewer_state is no longer wholly
    // null, though: as a seated member on the forum show path (channelId now threaded
    // into ViewerProjection::forPage) they carry the capabilities overlay. The guarantee
    // this test guards is that the VIEWER-SPECIFIC poll state stays absent for a
    // non-voter, not that capabilities are suppressed.
    expect($post['viewer_state'] ?? [])->not->toHaveKey('poll')
        ->and($post['viewer_state'] ?? [])->not->toHaveKey('own_reactions')
        ->and($post['viewer_state'] ?? [])->not->toHaveKey('vote');
});

// ===========================================================================
// AC4 — OQ#4 closed: poll voted is on the READ path, not only the vote response
// ===========================================================================

it('surfaces the per-viewer voted on a FRESH read with no prior vote response (OQ#4 closed)', function (): void {
    $sender = vpActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = vpChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148', 'dc8f4435-2c64-e562-95f3-3e636b555252']);
    $message = vpPollMessage($channel, $sender, allowMultiselect: true);

    // Record the votes (the vote endpoint is the write); the read below is a SEPARATE
    // request that must reconstruct the viewer's voted bit purely from stored ballots.
    vpVote($message, 'poll-1', 'A', '717982dd-6ff5-72fd-8e4c-2d9ceb205148', key: 'a')->assertOk();
    vpVote($message, 'poll-1', 'B', '717982dd-6ff5-72fd-8e4c-2d9ceb205148', key: 'b')->assertOk();

    expect(PollVote::query()->where('user_id', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->count())->toBe(2);

    // A brand-new GET (member-2 acting? no — member-1 re-reading) surfaces voted.
    $entry = vpEntry(vpHistory($channel, '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertOk(), (string) $message->getKey());

    $optionIds = $entry['viewer_state']['poll']['poll-1']['option_ids'];
    sort($optionIds);

    expect($entry['viewer_state']['poll']['poll-1']['voted'])->toBeTrue()
        ->and($optionIds)->toBe(['A', 'B']);
});

// ===========================================================================
// Slice 3 — per-message `read` overlay in viewer_state (membership-cursor derived)
// ===========================================================================

// AC1 — read:true at/under the cursor, read:false above it (created_at vs cursor).
it('sets read true for messages at/under the cursor and false for newer ones', function (): void {
    $author = vpActor('02bd92fa-a38a-aa6c-c0ea-75e59937a1ef');
    $channel = vpChannel(['02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', '1de9b0a3-0075-ae8c-303e-b420c103c320']);

    $t1 = Carbon::parse('2026-06-29 12:00:00');
    $older = vpMessageAt($channel, $author, $t1, body: 'older');
    $atCursor = vpMessageAt($channel, $author, $t1->copy()->addMinute(), body: 'at cursor');
    $newer = vpMessageAt($channel, $author, $t1->copy()->addMinutes(2), body: 'newer');

    // Cursor sits exactly on $atCursor's moment: older + atCursor are read, newer is not.
    vpSetCursor($channel, '1de9b0a3-0075-ae8c-303e-b420c103c320', $t1->copy()->addMinute());

    $response = vpHistory($channel, '1de9b0a3-0075-ae8c-303e-b420c103c320')->assertOk();

    expect(vpEntry($response, (string) $older->getKey())['viewer_state']['read'])->toBeTrue()
        ->and(vpEntry($response, (string) $atCursor->getKey())['viewer_state']['read'])->toBeTrue()
        ->and(vpEntry($response, (string) $newer->getKey())['viewer_state']['read'])->toBeFalse();
});

// AC2 — a never-read viewer (null cursor) reads nothing among foreign messages.
it('sets read false for every foreign message when the viewer has never read', function (): void {
    $author = vpActor('02bd92fa-a38a-aa6c-c0ea-75e59937a1ef');
    $channel = vpChannel(['02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', '1de9b0a3-0075-ae8c-303e-b420c103c320']);

    $t1 = Carbon::parse('2026-06-29 12:00:00');
    $first = vpMessageAt($channel, $author, $t1, body: 'first');
    $second = vpMessageAt($channel, $author, $t1->copy()->addMinute(), body: 'second');

    // reader joined with a null last_read_at (vpChannel never sets a cursor).
    $response = vpHistory($channel, '1de9b0a3-0075-ae8c-303e-b420c103c320')->assertOk();

    expect(vpEntry($response, (string) $first->getKey())['viewer_state']['read'])->toBeFalse()
        ->and(vpEntry($response, (string) $second->getKey())['viewer_state']['read'])->toBeFalse();
});

// AC3 — own-message policy: the viewer's OWN message omits `read`, a foreign one carries it.
it('omits read on the viewer own message and emits it on a foreign one', function (): void {
    $reader = vpActor('1de9b0a3-0075-ae8c-303e-b420c103c320');
    $author = vpActor('02bd92fa-a38a-aa6c-c0ea-75e59937a1ef');
    $channel = vpChannel(['1de9b0a3-0075-ae8c-303e-b420c103c320', '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef']);

    $t1 = Carbon::parse('2026-06-29 12:00:00');
    $mine = vpMessageAt($channel, $reader, $t1, body: 'mine');
    $theirs = vpMessageAt($channel, $author, $t1->copy()->addMinute(), body: 'theirs');

    // Cursor past both so the foreign one would read true — proving omission on own is
    // the sender-policy, not a false value.
    vpSetCursor($channel, '1de9b0a3-0075-ae8c-303e-b420c103c320', $t1->copy()->addMinutes(5));

    $response = vpHistory($channel, '1de9b0a3-0075-ae8c-303e-b420c103c320')->assertOk();

    $mineState = vpEntry($response, (string) $mine->getKey())['viewer_state'];
    $theirsState = vpEntry($response, (string) $theirs->getKey())['viewer_state'];

    // Own message: `read` key is absent entirely (mirrors countUnread/readBy sender exclusion).
    expect($mineState === null || ! array_key_exists('read', $mineState))->toBeTrue()
        // Foreign message: `read` present and true.
        ->and($theirsState['read'])->toBeTrue();
});

// AC4 — per-viewer correctness: two members at different cursors see different flags on
// the SAME foreign message.
it('shows two members at different cursors different read flags on the same message', function (): void {
    $author = vpActor('02bd92fa-a38a-aa6c-c0ea-75e59937a1ef');
    $channel = vpChannel(['02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', 'ae30cccc-e96d-b4bd-9087-efc431c00c9a', '9747503c-ed52-0729-250c-4fdbbe082267']);

    $t1 = Carbon::parse('2026-06-29 12:00:00');
    $message = vpMessageAt($channel, $author, $t1->copy()->addMinute(), body: 'shared');

    // reader-ahead read past the message; reader-behind's cursor sits before it.
    vpSetCursor($channel, 'ae30cccc-e96d-b4bd-9087-efc431c00c9a', $t1->copy()->addMinutes(2));
    vpSetCursor($channel, '9747503c-ed52-0729-250c-4fdbbe082267', $t1);

    $aheadEntry = vpEntry(vpHistory($channel, 'ae30cccc-e96d-b4bd-9087-efc431c00c9a')->assertOk(), (string) $message->getKey());
    $behindEntry = vpEntry(vpHistory($channel, '9747503c-ed52-0729-250c-4fdbbe082267')->assertOk(), (string) $message->getKey());

    expect($aheadEntry['viewer_state']['read'])->toBeTrue()
        ->and($behindEntry['viewer_state']['read'])->toBeFalse();
});

// AC5 — `read` is never persisted: reading history mutates no message/member row.
it('never persists the read overlay: reading history leaves message and member rows untouched', function (): void {
    $author = vpActor('02bd92fa-a38a-aa6c-c0ea-75e59937a1ef');
    $channel = vpChannel(['02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', '1de9b0a3-0075-ae8c-303e-b420c103c320']);

    $t1 = Carbon::parse('2026-06-29 12:00:00');
    $message = vpMessageAt($channel, $author, $t1, body: 'post');

    vpSetCursor($channel, '1de9b0a3-0075-ae8c-303e-b420c103c320', $t1->copy()->addMinute());

    $messagesTable = (new Message)->getTable();
    $membersTable = (new ChannelMember)->getTable();

    // Snapshot the raw storage before the read.
    $messageBefore = DB::table($messagesTable)->where('id', $message->getKey())->first();
    $memberBefore = DB::table($membersTable)
        ->where('channel_id', $channel->getKey())->where('user_id', '1de9b0a3-0075-ae8c-303e-b420c103c320')->first();

    $entry = vpEntry(vpHistory($channel, '1de9b0a3-0075-ae8c-303e-b420c103c320')->assertOk(), (string) $message->getKey());
    expect($entry['viewer_state']['read'])->toBeTrue();

    $messageAfter = DB::table($messagesTable)->where('id', $message->getKey())->first();
    $memberAfter = DB::table($membersTable)
        ->where('channel_id', $channel->getKey())->where('user_id', '1de9b0a3-0075-ae8c-303e-b420c103c320')->first();

    // read is read-time only: neither the message row nor the reader's cursor changed.
    expect($messageAfter)->toEqual($messageBefore)
        ->and($memberAfter)->toEqual($memberBefore);
});

// AC6 — the read overlay adds AT MOST one query (the single memberOf) and does NOT
// scale with page size.
it('adds a bounded, page-size-independent query cost for the read overlay', function (): void {
    $author = vpActor('02bd92fa-a38a-aa6c-c0ea-75e59937a1ef');
    $channel = vpChannel(['02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', '1de9b0a3-0075-ae8c-303e-b420c103c320']);

    $t1 = Carbon::parse('2026-06-29 12:00:00');

    // Small page (2 foreign messages).
    foreach (range(1, 2) as $i) {
        vpMessageAt($channel, $author, $t1->copy()->addSeconds($i), body: "s-{$i}");
    }
    vpSetCursor($channel, '1de9b0a3-0075-ae8c-303e-b420c103c320', $t1->copy()->addSeconds(1));

    $small = vpCountHistoryQueries($channel, '1de9b0a3-0075-ae8c-303e-b420c103c320');

    // Grow the page 4x (8 more foreign messages).
    foreach (range(3, 10) as $i) {
        vpMessageAt($channel, $author, $t1->copy()->addSeconds($i), body: "b-{$i}");
    }

    $large = vpCountHistoryQueries($channel, '1de9b0a3-0075-ae8c-303e-b420c103c320');

    // The read overlay is one memberOf() for the whole page; the total GET query count
    // stays flat as the page grows 5x.
    expect($large)->toBe($small);
});

it('adds exactly one query to the projection hook for the read overlay (isolated)', function (): void {
    $author = vpActor('02bd92fa-a38a-aa6c-c0ea-75e59937a1ef');
    $channel = vpChannel(['02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', '1de9b0a3-0075-ae8c-303e-b420c103c320']);

    $t1 = Carbon::parse('2026-06-29 12:00:00');
    $messages = [];
    foreach (range(1, 4) as $i) {
        $messages[] = vpMessageAt($channel, $author, $t1->copy()->addSeconds($i), body: "m-{$i}");
    }
    vpSetCursor($channel, '1de9b0a3-0075-ae8c-303e-b420c103c320', $t1->copy()->addSeconds(2));

    /** @var ViewerProjection $hook */
    $hook = app(ViewerProjection::class);

    // One listener, reset between measurements so both windows count cleanly.
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    // WITHOUT channelId: only the own_reactions batch query, no read overlay.
    $queries = 0;
    $noRead = $hook->forPage($messages, vpActor('1de9b0a3-0075-ae8c-303e-b420c103c320'), 'default');
    $without = $queries;

    // WITH channelId: a bounded, page-size-independent overhead regardless of the 4
    // msgs — the SINGLE shared memberOf() (feeds BOTH the read overlay and the slice-4
    // capabilities projection — not doubled), and one channels->find() for the channel
    // type the capabilities grant matrix keys on. Two constant queries, not per-message.
    $queries = 0;
    $withRead = $hook->forPage($messages, vpActor('1de9b0a3-0075-ae8c-303e-b420c103c320'), 'default', (string) $channel->getKey());
    $with = $queries;

    // messages[0] at t1+1s is at/under the t1+2s cursor (read true); messages[3] at
    // t1+4s is above it (read false).
    expect($with - $without)->toBe(2)
        // No read key without a channel; a read bit present for every foreign message with it.
        ->and($noRead[(string) $messages[0]->getKey()] ?? [])->not->toHaveKey('read')
        ->and($withRead[(string) $messages[0]->getKey()]['read'])->toBeTrue()
        ->and($withRead[(string) $messages[3]->getKey()]['read'])->toBeFalse();
});

// AC7 — standalone / non-member path: read is omitted gracefully.
it('omits the read overlay when no channelId is supplied (standalone path)', function (): void {
    $author = vpActor('02bd92fa-a38a-aa6c-c0ea-75e59937a1ef');
    $channel = vpChannel(['02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', '1de9b0a3-0075-ae8c-303e-b420c103c320']);

    $t1 = Carbon::parse('2026-06-29 12:00:00');
    $message = vpMessageAt($channel, $author, $t1, body: 'post');
    vpSetCursor($channel, '1de9b0a3-0075-ae8c-303e-b420c103c320', $t1->copy()->addMinute());

    // forPage with the default channelId=null: the read key never appears.
    $state = app(ViewerProjection::class)->forPage([$message], vpActor('1de9b0a3-0075-ae8c-303e-b420c103c320'), 'default');

    expect($state[(string) $message->getKey()] ?? [])->not->toHaveKey('read');
});

it('omits the read overlay for a viewer who can view but is not a member', function (): void {
    $author = vpActor('02bd92fa-a38a-aa6c-c0ea-75e59937a1ef');
    // Channel has author + reader as members; 'dfda0d32-069b-96bf-6c4e-a352feffd1b2' is NOT seated.
    $channel = vpChannel(['02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', '1de9b0a3-0075-ae8c-303e-b420c103c320']);

    $t1 = Carbon::parse('2026-06-29 12:00:00');
    $message = vpMessageAt($channel, $author, $t1, body: 'post');

    // A non-member viewer passed to forPage with the real channelId: memberOf misses,
    // so the overlay is skipped gracefully (no error, no read key).
    $state = app(ViewerProjection::class)->forPage(
        [$message],
        vpActor('dfda0d32-069b-96bf-6c4e-a352feffd1b2'),
        'default',
        (string) $channel->getKey(),
    );

    expect($state[(string) $message->getKey()] ?? [])->not->toHaveKey('read');
});

// AC8 — coexistence: `read` sits ALONGSIDE own_reactions and poll viewer_state on the
// same foreign message.
it('carries read alongside own_reactions and poll viewer_state on the same message', function (): void {
    $author = vpActor('02bd92fa-a38a-aa6c-c0ea-75e59937a1ef');
    $channel = vpChannel(['02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', '1de9b0a3-0075-ae8c-303e-b420c103c320']);

    $t1 = Carbon::parse('2026-06-29 12:00:00');
    Carbon::setTestNow($t1);
    $message = vpPollMessage($channel, $author, instanceId: 'combo-poll');
    Carbon::setTestNow();

    // The reader reacts and votes on the AUTHOR's poll message.
    Reaction::query()->create(['message_id' => $message->getKey(), 'user_id' => '1de9b0a3-0075-ae8c-303e-b420c103c320', 'emoji' => '🔥']);
    vpVote($message, 'combo-poll', 'A', '1de9b0a3-0075-ae8c-303e-b420c103c320', key: 'r1')->assertOk();

    // Cursor past the message so read is true.
    vpSetCursor($channel, '1de9b0a3-0075-ae8c-303e-b420c103c320', $t1->copy()->addMinute());

    $state = vpEntry(vpHistory($channel, '1de9b0a3-0075-ae8c-303e-b420c103c320')->assertOk(), (string) $message->getKey())['viewer_state'];

    expect($state['read'])->toBeTrue()
        ->and($state['own_reactions'])->toBe(['🔥'])
        ->and($state['poll']['combo-poll'])->toBe(['voted' => true, 'option_ids' => ['A']]);
});

// ===========================================================================
// Slice-3 review fixes — triangulate overlay ↔ real markRead cursor ↔ unreadCount,
// and omit the read bit on silent messages (parity with countUnread).
// ===========================================================================

it('agrees with the real markRead cursor and unreadCount (overlay↔cursor↔count triangulation)', function (): void {
    $author = vpActor('02bd92fa-a38a-aa6c-c0ea-75e59937a1ef');
    $reader = vpActor('1de9b0a3-0075-ae8c-303e-b420c103c320');
    $channel = vpChannel(['02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', '1de9b0a3-0075-ae8c-303e-b420c103c320']);

    // Three foreign messages at distinct, orderable moments.
    $m1 = vpMessageAt($channel, $author, Carbon::parse('2026-06-29 12:00:00'), body: 'first');
    $m2 = vpMessageAt($channel, $author, Carbon::parse('2026-06-29 12:01:00'), body: 'second');
    $m3 = vpMessageAt($channel, $author, Carbon::parse('2026-06-29 12:02:00'), body: 'third');

    // Advance the cursor through the REAL read path (markRead writes last_read_at=now())
    // up to m2 — not a synthetic forceFill — so the overlay is proved against the
    // authoritative message cursor, not a planted timestamp.
    Carbon::setTestNow(Carbon::parse('2026-06-29 12:05:00'));
    app(ReadReceiptService::class)->markRead($channel, $reader, upTo: $m2);
    Carbon::setTestNow();

    $response = vpHistory($channel, '1de9b0a3-0075-ae8c-303e-b420c103c320')->assertOk();

    // m1 and m2 are at/under the cursor → read; m3 is above it → unread.
    expect(vpEntry($response, (string) $m1->getKey())['viewer_state']['read'])->toBeTrue()
        ->and(vpEntry($response, (string) $m2->getKey())['viewer_state']['read'])->toBeTrue()
        ->and(vpEntry($response, (string) $m3->getKey())['viewer_state']['read'])->toBeFalse();

    // The count of read:false FOREIGN messages on the page reconciles with unreadCount.
    $unreadOnPage = collect((array) $response->json('data'))
        ->filter(fn (array $e): bool => ($e['viewer_state']['read'] ?? null) === false)
        ->count();

    expect($unreadOnPage)->toBe(
        app(ReadReceiptService::class)->unreadCount($channel, $reader),
    );
});

it('omits the read overlay on a silent foreign message (parity with countUnread)', function (): void {
    $author = vpActor('02bd92fa-a38a-aa6c-c0ea-75e59937a1ef');
    $reader = vpActor('1de9b0a3-0075-ae8c-303e-b420c103c320');
    $channel = vpChannel(['02bd92fa-a38a-aa6c-c0ea-75e59937a1ef', '1de9b0a3-0075-ae8c-303e-b420c103c320']);

    // A normal foreign message and a SILENT foreign one, both before the cursor.
    Carbon::setTestNow(Carbon::parse('2026-06-29 12:00:00'));
    $normal = vpPlainMessage($channel, $author, body: 'normal');
    $silent = vpService()->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $author,
        body: 'silent one',
        silent: true,
    ));
    Carbon::setTestNow();

    vpSetCursor($channel, '1de9b0a3-0075-ae8c-303e-b420c103c320', Carbon::parse('2026-06-29 12:05:00'));

    $response = vpHistory($channel, '1de9b0a3-0075-ae8c-303e-b420c103c320')->assertOk();

    // The normal message carries read:true; the silent one omits the key entirely.
    expect(vpEntry($response, (string) $normal->getKey())['viewer_state']['read'])->toBeTrue();

    $silentState = vpEntry($response, (string) $silent->getKey())['viewer_state'] ?? [];
    expect($silentState)->not->toHaveKey('read');
});
