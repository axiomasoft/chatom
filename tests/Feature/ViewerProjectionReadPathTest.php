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
        'created_by' => $memberIds[0] ?? 'creator',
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
    $sender = vpActor('member-1');
    $channel = vpChannel(['member-1']);

    // Three distinct poll instances (each on its own message), the viewer votes on each.
    $pairs = [];
    foreach (['p-1', 'p-2', 'p-3'] as $i => $instanceId) {
        $message = vpPollMessage($channel, $sender, instanceId: $instanceId);
        vpVote($message, $instanceId, 'A', 'member-1', key: "k-{$i}")->assertOk();
        $pairs[] = ['messageId' => (string) $message->getKey(), 'instanceId' => $instanceId];
    }

    $handler = app(PollHandler::class);

    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    $projection = $handler->projectForViewer('member-1', $pairs);

    // O(1) in the number of instances: one batched join, not one query per poll. The
    // map is keyed by message id then instance id (a node id is unique only per message).
    expect($queries)->toBe(1)
        ->and($projection)->toHaveKeys([$pairs[0]['messageId'], $pairs[1]['messageId'], $pairs[2]['messageId']])
        ->and($projection[$pairs[0]['messageId']]['p-1'])->toBe(['voted' => true, 'option_ids' => ['A']]);
});

it('omits an instance the viewer never voted on from the projection (sparse map)', function (): void {
    $sender = vpActor('member-1');
    $channel = vpChannel(['member-1']);

    $voted = vpPollMessage($channel, $sender, instanceId: 'voted-poll');
    $untouched = vpPollMessage($channel, $sender, instanceId: 'untouched-poll');

    vpVote($voted, 'voted-poll', 'A', 'member-1', key: 'k1')->assertOk();

    $projection = app(PollHandler::class)->projectForViewer('member-1', [
        ['messageId' => (string) $voted->getKey(), 'instanceId' => 'voted-poll'],
        ['messageId' => (string) $untouched->getKey(), 'instanceId' => 'untouched-poll'],
    ]);

    expect($projection)->toHaveKey((string) $voted->getKey())
        ->and($projection)->not->toHaveKey((string) $untouched->getKey());
});

it('keys projection by (message, instance) so a shared instance_id never crosses messages (regression)', function (): void {
    $sender = vpActor('member-1');
    $channel = vpChannel(['member-1']);

    // Two messages REUSING the same document-node instance_id — it is unique only
    // within a message (the child-row key is (message_id, instance_id)).
    $first = vpPollMessage($channel, $sender, instanceId: 'dup');
    $second = vpPollMessage($channel, $sender, instanceId: 'dup');

    // The viewer votes ONLY on the first message's poll.
    vpVote($first, 'dup', 'A', 'member-1', key: 'k1')->assertOk();

    $projection = app(PollHandler::class)->projectForViewer('member-1', [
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
        ->and($handler->projectForViewer('member-1', []))->toBe([]);
});

// ===========================================================================
// AC2 — GET history nests viewer_state: own_reactions + poll voted/option_ids
// ===========================================================================

it('nests own_reactions for the acting viewer on GET history', function (): void {
    $sender = vpActor('member-1');
    $channel = vpChannel(['member-1']);
    $message = vpPlainMessage($channel, $sender);

    Reaction::query()->create([
        'message_id' => $message->getKey(),
        'user_id' => 'member-1',
        'emoji' => '👍',
    ]);

    $response = vpHistory($channel, 'member-1')->assertOk();
    $entry = vpEntry($response, (string) $message->getKey());

    expect($entry)->not->toBeNull()
        ->and($entry['viewer_state']['own_reactions'])->toBe(['👍']);
});

it('nests poll voted/option_ids for the acting viewer on GET history', function (): void {
    $sender = vpActor('member-1');
    $channel = vpChannel(['member-1']);
    $message = vpPollMessage($channel, $sender);

    vpVote($message, 'poll-1', 'A', 'member-1', key: 'k1')->assertOk();

    $response = vpHistory($channel, 'member-1')->assertOk();
    $entry = vpEntry($response, (string) $message->getKey());

    expect($entry)->not->toBeNull()
        ->and($entry['viewer_state']['poll']['poll-1'])
        ->toBe(['voted' => true, 'option_ids' => ['A']]);
});

it('nests both own_reactions and poll state on the same message', function (): void {
    $sender = vpActor('member-1');
    $channel = vpChannel(['member-1']);
    $message = vpPollMessage($channel, $sender);

    Reaction::query()->create([
        'message_id' => $message->getKey(),
        'user_id' => 'member-1',
        'emoji' => '🔥',
    ]);
    vpVote($message, 'poll-1', 'A', 'member-1', key: 'k1')->assertOk();

    $entry = vpEntry(vpHistory($channel, 'member-1')->assertOk(), (string) $message->getKey());

    expect($entry['viewer_state']['own_reactions'])->toBe(['🔥'])
        ->and($entry['viewer_state']['poll']['poll-1']['voted'])->toBeTrue();
});

it('returns viewer_state null when the viewer has no reactions and no votes', function (): void {
    $sender = vpActor('member-1');
    $channel = vpChannel(['member-1']);
    $message = vpPollMessage($channel, $sender);

    // member-1 has not voted and not reacted: the block is omitted (null).
    $entry = vpEntry(vpHistory($channel, 'member-1')->assertOk(), (string) $message->getKey());

    expect($entry['viewer_state'])->toBeNull();
});

// ===========================================================================
// AC3 — per-distinct-viewer correctness + no cross-viewer leakage
// ===========================================================================

it('shows each distinct viewer ONLY their own poll vote (no cross-viewer leak)', function (): void {
    $sender = vpActor('member-1');
    $channel = vpChannel(['member-1', 'member-2']);
    $message = vpPollMessage($channel, $sender);

    vpVote($message, 'poll-1', 'A', 'member-1', key: 'a')->assertOk();
    vpVote($message, 'poll-1', 'B', 'member-2', key: 'b')->assertOk();

    $aEntry = vpEntry(vpHistory($channel, 'member-1')->assertOk(), (string) $message->getKey());
    $bEntry = vpEntry(vpHistory($channel, 'member-2')->assertOk(), (string) $message->getKey());

    // Viewer A sees A's ballot, viewer B sees B's — never the other's.
    expect($aEntry['viewer_state']['poll']['poll-1']['option_ids'])->toBe(['A'])
        ->and($bEntry['viewer_state']['poll']['poll-1']['option_ids'])->toBe(['B']);
});

it('shows each distinct viewer ONLY their own reactions', function (): void {
    $sender = vpActor('member-1');
    $channel = vpChannel(['member-1', 'member-2']);
    $message = vpPlainMessage($channel, $sender);

    Reaction::query()->create(['message_id' => $message->getKey(), 'user_id' => 'member-1', 'emoji' => '👍']);
    Reaction::query()->create(['message_id' => $message->getKey(), 'user_id' => 'member-2', 'emoji' => '😀']);

    $aEntry = vpEntry(vpHistory($channel, 'member-1')->assertOk(), (string) $message->getKey());
    $bEntry = vpEntry(vpHistory($channel, 'member-2')->assertOk(), (string) $message->getKey());

    expect($aEntry['viewer_state']['own_reactions'])->toBe(['👍'])
        ->and($bEntry['viewer_state']['own_reactions'])->toBe(['😀']);
});

it('shows a non-voting viewer no poll viewer_state while the shared tally stays intact', function (): void {
    $sender = vpActor('member-1');
    $channel = vpChannel(['member-1', 'member-2']);
    $message = vpPollMessage($channel, $sender);

    vpVote($message, 'poll-1', 'A', 'member-1', key: 'a')->assertOk();

    // member-2 never voted: no poll viewer_state for this message (slice 3 adds only
    // the per-message `read` overlay, false for a member who has not read another's post)...
    $entry = vpEntry(vpHistory($channel, 'member-2')->assertOk(), (string) $message->getKey());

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
    $sender = vpActor('member-1');
    $channel = vpChannel(['member-1']);
    $message = vpPollMessage($channel, $sender);

    vpVote($message, 'poll-1', 'A', 'member-1', key: 'k1')->assertOk();

    vpHistory($channel, 'member-1')->assertOk();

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
    $sender = vpActor('member-1');
    $channel = vpChannel(['member-1']);

    // Five messages, each its OWN poll instance, the viewer votes on each + reacts.
    $messages = [];
    foreach (range(1, 5) as $i) {
        $instanceId = "poll-{$i}";
        $message = vpPollMessage($channel, $sender, instanceId: $instanceId);
        Reaction::query()->create(['message_id' => $message->getKey(), 'user_id' => 'member-1', 'emoji' => '👍']);
        vpVote($message, $instanceId, 'A', 'member-1', key: "k-{$i}")->assertOk();
        $messages[] = $message;
    }

    // Isolate ONLY the viewer-projection cost: build the same page and run the hook.
    /** @var ViewerProjection $hook */
    $hook = app(ViewerProjection::class);

    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    $state = $hook->forPage($messages, vpActor('member-1'), 'default');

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
    $sender = vpActor('member-1');
    $channel = vpChannel(['member-1']);

    // Small page (2 reacted+voted poll messages).
    foreach (['s-1', 's-2'] as $i => $instanceId) {
        $m = vpPollMessage($channel, $sender, instanceId: $instanceId);
        Reaction::query()->create(['message_id' => $m->getKey(), 'user_id' => 'member-1', 'emoji' => '👍']);
        vpVote($m, $instanceId, 'A', 'member-1', key: "s{$i}")->assertOk();
    }

    $small = vpCountHistoryQueries($channel, 'member-1');

    // Grow the channel to a larger page (5 more poll messages, all reacted+voted).
    foreach (['b-1', 'b-2', 'b-3', 'b-4', 'b-5'] as $i => $instanceId) {
        $m = vpPollMessage($channel, $sender, instanceId: $instanceId);
        Reaction::query()->create(['message_id' => $m->getKey(), 'user_id' => 'member-1', 'emoji' => '👍']);
        vpVote($m, $instanceId, 'A', 'member-1', key: "b{$i}")->assertOk();
    }

    $large = vpCountHistoryQueries($channel, 'member-1');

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
        ['X-Chatom-Actor' => 'owner-1'],
    )->assertCreated();

    $slug = $created->json('data.slug');
    $channelId = $created->json('data.channel_id');
    // The topic channel lives on the FORUM panel (forum_channels), so resolve and post
    // on the forum panel — the poll message and its vote stay in the isolated schema.
    $channel = ForumChannel::query()->findOrFail($channelId);

    // Past the forum_topic 5s slow-mode floor so the poll post is not rate-limited.
    Carbon::setTestNow(now()->addSeconds(10));

    $pollMessage = vpPollMessage($channel, vpActor('owner-1'), instanceId: 'forum-poll', panel: 'forum');
    vpVote($pollMessage, 'forum-poll', 'B', 'owner-1', key: 'fk', panel: 'forum')->assertOk();

    $response = test()->getJson(
        route('chatom.forum.topics.show', ['slug' => $slug]),
        ['X-Chatom-Actor' => 'owner-1'],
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
        ['X-Chatom-Actor' => 'owner-1'],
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
        'user_id' => 'reader-2',
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    $pollMessage = vpPollMessage($channel, vpActor('owner-1'), instanceId: 'shared-poll', panel: 'forum');
    vpVote($pollMessage, 'shared-poll', 'A', 'owner-1', key: 'o', panel: 'forum')->assertOk();

    // reader-2 has NOT voted: their forum read carries no poll viewer_state.
    $response = test()->getJson(
        route('chatom.forum.topics.show', ['slug' => $slug]),
        ['X-Chatom-Actor' => 'reader-2'],
    )->assertOk();

    $post = collect($response->json('posts.data'))
        ->firstWhere('id', (string) $pollMessage->getKey());

    Carbon::setTestNow();

    expect($post['viewer_state'])->toBeNull();
});

// ===========================================================================
// AC4 — OQ#4 closed: poll voted is on the READ path, not only the vote response
// ===========================================================================

it('surfaces the per-viewer voted on a FRESH read with no prior vote response (OQ#4 closed)', function (): void {
    $sender = vpActor('member-1');
    $channel = vpChannel(['member-1', 'member-2']);
    $message = vpPollMessage($channel, $sender, allowMultiselect: true);

    // Record the votes (the vote endpoint is the write); the read below is a SEPARATE
    // request that must reconstruct the viewer's voted bit purely from stored ballots.
    vpVote($message, 'poll-1', 'A', 'member-1', key: 'a')->assertOk();
    vpVote($message, 'poll-1', 'B', 'member-1', key: 'b')->assertOk();

    expect(PollVote::query()->where('user_id', 'member-1')->count())->toBe(2);

    // A brand-new GET (member-2 acting? no — member-1 re-reading) surfaces voted.
    $entry = vpEntry(vpHistory($channel, 'member-1')->assertOk(), (string) $message->getKey());

    $optionIds = $entry['viewer_state']['poll']['poll-1']['option_ids'];
    sort($optionIds);

    expect($entry['viewer_state']['poll']['poll-1']['voted'])->toBeTrue()
        ->and($optionIds)->toBe(['A', 'B']);
});
