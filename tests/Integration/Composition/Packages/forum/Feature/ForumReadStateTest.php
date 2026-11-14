<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\ReadState\Internal\Models\ForumTopicUserState;
use Chatom\Forum\ReadState\Internal\Persistence\ForumReadStateReadRepository;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionLevel;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionTarget;
use Chatom\Forum\Subscriptions\Internal\Models\ForumSubscription;
use Chatom\Forum\Taxonomy\Internal\Models\ForumCategory;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTag;
use Chatom\Members\Enums\MemberRole;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\DeleteMessage;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Enums\DeleteScope;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

/**
 * Slice forum-6 (read-tracking + subscriptions) end-to-end against the real registered
 * routes on SQLite + Null drivers:
 *   - POST   /forum/topics/{slug}/read       = chatom.forum.topics.read
 *   - GET    /forum/topics                    = chatom.forum.topics.index (viewer_state)
 *   - GET    /forum/subscriptions             = chatom.forum.subscriptions.index
 *   - POST   /forum/subscriptions             = chatom.forum.subscriptions.store
 *   - PUT    /forum/subscriptions             = chatom.forum.subscriptions.update
 *   - DELETE /forum/subscriptions             = chatom.forum.subscriptions.destroy
 *
 * Drives the full vertical: the FORWARD-ONLY high-watermark (last_seen_post_number on
 * chatom_forum_topic_user_state, one row per (member, channel), forward-only + race-safe
 * via the composite-PK upsert in ForumReadStateStoreRepository); the message_id ->
 * ordinal resolution (a foreign message is a 422); the PER-VIEWER, BATCHED unread
 * indicator merged sparsely into ForumTopicResource.viewer_state on the topic list,
 * suppressed by a muted subscription; and the subscription CRUD keyed on the unique
 * (member, target_type, target_id) triple.
 *
 * Actor wiring mirrors ForumVoteTest / ForumAcceptAnswerTest: a header-driven
 * ActorProvider bound via config('chatom.user.resolver') resolves the acting Actor
 * from X-Chatom-Actor. openReadTopic() seats its author as Owner; extra viewers are
 * seated explicitly in the forum space roster so the membership gate admits them.
 */
uses(RefreshDatabase::class);

// ---------------------------------------------------------------------------
// Test actor wiring — a header-driven ActorProvider bound via config
// ---------------------------------------------------------------------------

function readActor(string|int $id): Actor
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

            return $id === null || $id === '' ? null : readActor($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return readActor($id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);

    // Keep the side-effect pipes silent on Null transports.
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

afterEach(function (): void {
    // Extra replies advance the clock past the slow-mode floor; reset it so the fixed
    // test time never leaks into the next test.
    Carbon::setTestNow();
});

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/**
 * @return array<string, string>
 */
function readHeaders(string|int $actorId): array
{
    return ['X-Chatom-Actor' => (string) $actorId];
}

function readUrl(string $name, array $parameters = []): string
{
    return route('chatom.forum.'.$name, $parameters);
}

/**
 * Open a topic over HTTP and return [channelId, firstMessageId, slug].
 *
 * @return array{0: string, 1: string, 2: string}
 */
function openReadTopic(string|int $authorId = '25f2b827-1f7f-fa7e-5a33-96421f54155f', string $title = 'Read Topic', array $extra = []): array
{
    $created = test()->postJson(
        readUrl('topics.store'),
        array_merge(['title' => $title, 'body' => 'first post'], $extra),
        readHeaders($authorId),
    )->assertCreated();

    return [
        (string) $created->json('data.channel_id'),
        (string) $created->json('data.first_message_id'),
        (string) $created->json('data.slug'),
    ];
}

/**
 * Seat an actor on a channel in the forum space roster so the membership gate admits
 * them (read-tracking + topic subscription require membership).
 */
function seatReader(string $channelId, string|int $actorId, MemberRole $role = MemberRole::Member): void
{
    ForumMember::query()->create([
        'channel_id' => $channelId,
        'actor_type' => 'user', 'actor_id' => $actorId,
        'channel_role' => $role,
        'joined_at' => now(),
        'notifications' => true,
    ]);
}

/**
 * Post an extra reply into a forum channel (past the 5s slow-mode floor) and return its
 * message id — bumps the topic's latest post ordinal.
 */
function postReadReply(string $channelId, string $body, string|int $actorId): string
{
    Carbon::setTestNow(now()->addSeconds(10));

    $reply = test()->postJson(
        route('chatom.messages.store', ['channel' => $channelId]),
        ['body' => $body, 'space' => 'forum'],
        readHeaders($actorId),
    )->assertCreated();

    return (string) $reply->json('data.id');
}

/**
 * Advance the viewer's read watermark on a topic over HTTP.
 */
function markRead(string $slug, array $payload, string|int $actorId): TestResponse
{
    return test()->postJson(
        readUrl('topics.read', ['slug' => $slug]),
        $payload,
        readHeaders($actorId),
    );
}

/**
 * Create a forum category (its own helper so this suite does not depend on another
 * test file's function definitions).
 */
function makeReadCategory(string $slug): ForumCategory
{
    return ForumCategory::query()->create([
        'slug' => $slug,
        'title' => ucfirst($slug),
        'position' => 0,
    ]);
}

/**
 * Create a forum tag.
 */
function makeReadTag(string $slug): ForumTag
{
    return ForumTag::query()->create([
        'slug' => $slug,
        'title' => ucfirst($slug),
        'type' => 'facet',
        'is_restricted' => false,
    ]);
}

/**
 * Fetch the topic list page for a viewer.
 */
function topicListFor(string|int $actorId, string $query = ''): TestResponse
{
    return test()
        ->getJson(readUrl('topics.index').$query, readHeaders($actorId))
        ->assertOk();
}

/**
 * The viewer_state block for the topic with the given slug on a list page, or null.
 *
 * @return array<string, mixed>|null
 */
function viewerStateForSlug(TestResponse $page, string $slug): ?array
{
    $row = collect($page->json('data'))->firstWhere('slug', $slug);

    return $row['viewer_state'] ?? null;
}

it('keeps later posts unread when a read post is hidden or deleted', function (bool $delete): void {
    $author = '25f2b827-1f7f-fa7e-5a33-96421f54155f';
    [$channel, $first, $slug] = openReadTopic($author);
    postReadReply($channel, 'second', $author);
    markRead($slug, ['message_id' => $first], $author)->assertOk();
    postReadReply($channel, 'third', $author);

    if ($delete) {
        ForumMessage::query()->whereKey($first)->delete();
    } else {
        ForumMessage::query()->whereKey($first)->update(['status' => 'hidden']);
    }

    expect(viewerStateForSlug(topicListFor($author), $slug)['read']['unread_count'])->toBe(2);
})->with([false, true]);

it('excludes a personal hide from unread without changing another readers count', function (): void {
    $author = '25f2b827-1f7f-fa7e-5a33-96421f54155f';
    $viewer = '22222222-2222-4222-8222-222222222222';
    [$channel, $first, $slug] = openReadTopic($author);
    seatReader($channel, $viewer);
    $reply = postReadReply($channel, 'unread reply', $author);
    markRead($slug, ['message_id' => $first], $author)->assertOk();
    app(Messages::class)->delete(new DeleteMessage(MessageId::from($reply), ActorRef::of('user', $author), DeleteScope::SelfOnly, 1, SpaceId::from('forum')));

    expect(viewerStateForSlug(topicListFor($author), $slug))->toBeNull()
        ->and(viewerStateForSlug(topicListFor($viewer), $slug)['read']['unread_count'])->toBe(2);
});

// ===========================================================================
// route registration
// ===========================================================================

it('registers the read-tracking and subscription routes under the chatom prefix', function (): void {
    expect(readUrl('topics.read', ['slug' => 'a-topic']))->toContain('forum/topics/a-topic/read')
        ->and(readUrl('subscriptions.index'))->toContain('forum/subscriptions')
        ->and(readUrl('subscriptions.store'))->toContain('forum/subscriptions')
        ->and(readUrl('subscriptions.destroy'))->toContain('forum/subscriptions');
});

// ===========================================================================
// AC1 — READ watermark: upsert, forward-only, idempotent, one row per (member, channel)
// ===========================================================================

it('upserts the read watermark with last_seen_post_number and last_read_at', function (): void {
    [$channelId, , $slug] = openReadTopic();
    postReadReply($channelId, 'post 2', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    $response = markRead($slug, ['post_number' => 2], '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    $response->assertJsonPath('data.channel_id', $channelId)
        ->assertJsonPath('data.member.id', '25f2b827-1f7f-fa7e-5a33-96421f54155f')
        ->assertJsonPath('data.last_seen_post_number', 2);
    expect($response->json('data.last_read_at'))->not->toBeNull();

    // Exactly one row exists carrying the watermark.
    expect(ForumTopicUserState::query()->count())->toBe(1);

    $row = ForumTopicUserState::query()->first();
    expect((string) $row->member_id)->toBe('25f2b827-1f7f-fa7e-5a33-96421f54155f')
        ->and((string) $row->channel_id)->toBe($channelId)
        ->and($row->last_seen_post_number)->toBe(2)
        ->and($row->last_read_at)->not->toBeNull()
        ->and($row->notification_level)->toBe('normal');
});

it('never moves the watermark backwards — a lower post_number keeps the max', function (): void {
    [$channelId, , $slug] = openReadTopic();
    postReadReply($channelId, 'post 2', '25f2b827-1f7f-fa7e-5a33-96421f54155f');
    postReadReply($channelId, 'post 3', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    // Advance to 3, then attempt to regress to 1.
    markRead($slug, ['post_number' => 3], '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();
    $regressed = markRead($slug, ['post_number' => 1], '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    // The effective watermark stays at the max (3), never regressed to 1.
    $regressed->assertJsonPath('data.last_seen_post_number', 3);
    expect((int) ForumTopicUserState::query()->value('last_seen_post_number'))->toBe(3);
});

it('is idempotent: re-reading the same post keeps one row and the same watermark', function (): void {
    [$channelId, , $slug] = openReadTopic();
    postReadReply($channelId, 'post 2', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    markRead($slug, ['post_number' => 2], '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();
    markRead($slug, ['post_number' => 2], '25f2b827-1f7f-fa7e-5a33-96421f54155f')
        ->assertOk()
        ->assertJsonPath('data.last_seen_post_number', 2);

    expect(ForumTopicUserState::query()->count())->toBe(1)
        ->and((int) ForumTopicUserState::query()->value('last_seen_post_number'))->toBe(2);
});

it('keeps exactly one row per (member, channel) across two sequential reads (race-safe upsert path)', function (): void {
    [$channelId, , $slug] = openReadTopic();
    postReadReply($channelId, 'post 2', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    // Two sequential reads by the same member on the same topic never create two rows —
    // the composite-PK upsert collides and updates in place.
    markRead($slug, ['post_number' => 1], '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();
    markRead($slug, ['post_number' => 2], '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    expect(ForumTopicUserState::query()
        ->where('member_id', '25f2b827-1f7f-fa7e-5a33-96421f54155f')
        ->where('channel_id', $channelId)
        ->count())->toBe(1);

    // A second insert path is structurally impossible: the table's primary key is the
    // composite (member_type, member_id, channel_id), so a duplicate watermark collides and updates.
    $indexes = Schema::getIndexes((new ForumTopicUserState)->getTable());
    $primary = collect($indexes)->firstWhere('primary', true);

    expect($primary)->not->toBeNull()
        ->and($primary['columns'])->toEqualCanonicalizing(['member_type', 'member_id', 'channel_id']);
});

it('clamps an over-large post_number to the topics latest post', function (): void {
    [$channelId, , $slug] = openReadTopic();
    postReadReply($channelId, 'post 2', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    // Only two posts exist; asking to read post 999 clamps to the latest (2).
    markRead($slug, ['post_number' => 999], '25f2b827-1f7f-fa7e-5a33-96421f54155f')
        ->assertOk()
        ->assertJsonPath('data.last_seen_post_number', 2);
});

// ===========================================================================
// AC2 — READ via message_id: resolves to ordinal; foreign message 422; auth
// ===========================================================================

it('resolves a message_id to its post ordinal within the topic', function (): void {
    [$channelId, $firstMessageId, $slug] = openReadTopic();
    $second = postReadReply($channelId, 'post 2', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    // The first post is ordinal 1, the second is ordinal 2.
    markRead($slug, ['message_id' => $firstMessageId], '25f2b827-1f7f-fa7e-5a33-96421f54155f')
        ->assertOk()
        ->assertJsonPath('data.last_seen_post_number', 1);

    markRead($slug, ['message_id' => $second], '25f2b827-1f7f-fa7e-5a33-96421f54155f')
        ->assertOk()
        ->assertJsonPath('data.last_seen_post_number', 2);
});

it('422s a message_id that does not belong to the topics channel', function (): void {
    [, , $slugA] = openReadTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', 'Topic A');

    // A real, resolvable message that lives in a DIFFERENT topic's channel.
    [$channelB] = openReadTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', 'Topic B');
    $foreign = postReadReply($channelB, 'foreign post', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    markRead($slugA, ['message_id' => $foreign], '25f2b827-1f7f-fa7e-5a33-96421f54155f')
        ->assertStatus(422)
        ->assertJsonFragment(['pointer' => '#/message_id']);

    // No watermark row was written for topic A's channel.
    expect(ForumTopicUserState::query()->count())->toBe(0);
});

it('refuses noncanonical read targets before issuing a message lookup', function (): void {
    [$channelId, $messageId] = openReadTopic();
    $reads = app(ForumReadStateReadRepository::class);

    expect($reads->postNumberOf($channelId, $messageId))->toBe(1);

    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    foreach (['not-a-key', 'AAAAAAAA-AAAA-7AAA-8AAA-AAAAAAAAAAAA', ' '.$messageId] as $invalid) {
        expect($reads->postNumberOf($channelId, $invalid))->toBeNull();
    }

    expect($reads->postNumberOf('not-a-key', $messageId))->toBeNull()
        ->and($queries)->toBe([]);
});

it('422s an invalid read message key without changing the watermark', function (): void {
    [, , $slug] = openReadTopic();

    markRead($slug, ['message_id' => 'not-a-key'], '25f2b827-1f7f-fa7e-5a33-96421f54155f')
        ->assertStatus(422)
        ->assertJsonFragment(['pointer' => '#/message_id']);

    expect(ForumTopicUserState::query()->count())->toBe(0);
});

it('404s a read from a non-member of the topic channel, like an unknown topic', function (): void {
    [, , $slug] = openReadTopic();

    markRead($slug, ['post_number' => 1], 'bed945e0-718a-8762-91b2-2dd13f70586a')->assertStatus(404)->assertJsonPath('code', 'channel_not_found');

    expect(ForumTopicUserState::query()->count())->toBe(0);
});

it('401s the read route when no actor can be resolved', function (): void {
    [, , $slug] = openReadTopic();

    test()->postJson(readUrl('topics.read', ['slug' => $slug]), ['post_number' => 1])
        ->assertStatus(401);

    expect(ForumTopicUserState::query()->count())->toBe(0);
});

it('lets a seated member advance their own watermark', function (): void {
    [$channelId, , $slug] = openReadTopic();
    postReadReply($channelId, 'post 2', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    seatReader($channelId, '717982dd-6ff5-72fd-8e4c-2d9ceb205148', MemberRole::Member);

    markRead($slug, ['post_number' => 2], '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertOk()
        ->assertJsonPath('data.member.id', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertJsonPath('data.last_seen_post_number', 2);
});

// ===========================================================================
// AC3 — PER-VIEWER UNREAD on the topic list
// ===========================================================================

it('surfaces unread in viewer_state when posts exist past the viewers watermark', function (): void {
    [$channelId, , $slug] = openReadTopic();
    postReadReply($channelId, 'post 2', '25f2b827-1f7f-fa7e-5a33-96421f54155f');
    postReadReply($channelId, 'post 3', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    // The viewer read only up to post 1 — posts 2 and 3 are unread.
    markRead($slug, ['post_number' => 1], '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    $state = viewerStateForSlug(topicListFor('25f2b827-1f7f-fa7e-5a33-96421f54155f'), $slug);

    expect($state)->not->toBeNull()
        ->and($state['read']['status'])->toBe('unread')
        ->and($state['read']['last_seen_post_number'])->toBe(1)
        ->and($state['read']['latest_post_number'])->toBe(3)
        ->and($state['read']['unread_count'])->toBe(2);
});

it('counts no pending or hidden post in post numbers, and refuses one as a read target like a foreign post', function (): void {
    [$channelId, , $slug] = openReadTopic();
    $shown = postReadReply($channelId, 'post 2', '25f2b827-1f7f-fa7e-5a33-96421f54155f');
    $hidden = postReadReply($channelId, 'post 3', '25f2b827-1f7f-fa7e-5a33-96421f54155f');
    $pending = postReadReply($channelId, 'post 4', '25f2b827-1f7f-fa7e-5a33-96421f54155f');
    ForumMessage::query()->whereKey($hidden)->update(['status' => MessageStatus::Hidden->value]);
    ForumMessage::query()->whereKey($pending)->update(['status' => MessageStatus::Pending->value]);
    seatReader($channelId, '16f527f2-2123-88d1-43c3-d92dbc38ddc2');

    $state = viewerStateForSlug(topicListFor('16f527f2-2123-88d1-43c3-d92dbc38ddc2'), $slug);

    expect($state['read']['latest_post_number'])->toBe(2)
        ->and($state['read']['unread_count'])->toBe(2);

    foreach ([$hidden, $pending] as $withheld) {
        markRead($slug, ['message_id' => $withheld], '16f527f2-2123-88d1-43c3-d92dbc38ddc2')
            ->assertStatus(422)
            ->assertJsonFragment(['pointer' => '#/message_id']);
    }

    markRead($slug, ['message_id' => $shown], '16f527f2-2123-88d1-43c3-d92dbc38ddc2')
        ->assertOk()
        ->assertJsonPath('data.last_seen_post_number', 2);
    markRead($slug, ['post_number' => 4], '16f527f2-2123-88d1-43c3-d92dbc38ddc2')
        ->assertOk()
        ->assertJsonPath('data.last_seen_post_number', 2);
});

it('marks a never-opened topic as new-since for the viewer', function (): void {
    [$channelId, , $slug] = openReadTopic();
    postReadReply($channelId, 'post 2', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    // owner-1 authored the topic but has no watermark row — the whole topic is new.
    $state = viewerStateForSlug(topicListFor('25f2b827-1f7f-fa7e-5a33-96421f54155f'), $slug);

    expect($state)->not->toBeNull()
        ->and($state['read']['status'])->toBe('new-since')
        ->and($state['read']['last_seen_post_number'])->toBe(0)
        ->and($state['read']['unread_count'])->toBe(2);
});

it('clears the unread indicator once the viewer reads to the latest post (sparse)', function (): void {
    [$channelId, , $slug] = openReadTopic();
    postReadReply($channelId, 'post 2', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    // Read to the latest post (2) — nothing unread remains, so viewer_state is sparse.
    markRead($slug, ['post_number' => 2], '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    $state = viewerStateForSlug(topicListFor('25f2b827-1f7f-fa7e-5a33-96421f54155f'), $slug);

    expect($state)->toBeNull();
});

it('is correct per DISTINCT viewer on the same page', function (): void {
    [$channelId, , $slug] = openReadTopic();
    postReadReply($channelId, 'post 2', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    seatReader($channelId, '0e3d4925-8847-312f-1e15-4a2d0100e559', MemberRole::Member);

    // Viewer A reads to the latest post; viewer B never opens the topic.
    markRead($slug, ['post_number' => 2], '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    $forA = viewerStateForSlug(topicListFor('25f2b827-1f7f-fa7e-5a33-96421f54155f'), $slug);
    $forB = viewerStateForSlug(topicListFor('0e3d4925-8847-312f-1e15-4a2d0100e559'), $slug);

    // A is fully read (sparse null); B has the whole topic new — different per viewer.
    expect($forA)->toBeNull()
        ->and($forB)->not->toBeNull()
        ->and($forB['read']['status'])->toBe('new-since')
        ->and($forB['read']['unread_count'])->toBe(2);
});

it('suppresses the unread indicator for a MUTED topic subscription', function (): void {
    [$channelId, , $slug] = openReadTopic();
    postReadReply($channelId, 'post 2', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    // Sanity: without a mute the topic shows new-since.
    expect(viewerStateForSlug(topicListFor('25f2b827-1f7f-fa7e-5a33-96421f54155f'), $slug))->not->toBeNull();

    // Mute the topic subscription — the indicator is suppressed despite unread posts.
    test()->postJson(readUrl('subscriptions.store'), [
        'target_type' => ForumSubscriptionTarget::Topic->value,
        'target_id' => $channelId,
        'level' => ForumSubscriptionLevel::Muted->value,
    ], readHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))->assertCreated();

    expect(viewerStateForSlug(topicListFor('25f2b827-1f7f-fa7e-5a33-96421f54155f'), $slug))->toBeNull();
});

it('persists an unmuted subscription level and keeps new and unread indicators tied to the watermark', function (string $level): void {
    [$channelId, , $slug] = openReadTopic();
    postReadReply($channelId, 'another post', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    $this->postJson(readUrl('subscriptions.store'), [
        'target_type' => 'topic', 'target_id' => $channelId, 'level' => $level,
    ], readHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))
        ->assertCreated()
        ->assertJsonPath('data.level', $level);

    expect(ForumSubscription::query()->sole()->level->value)->toBe($level);
    $this->getJson(readUrl('subscriptions.index'), readHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))
        ->assertOk()->assertJsonPath('data.0.level', $level);

    $new = viewerStateForSlug(topicListFor('25f2b827-1f7f-fa7e-5a33-96421f54155f'), $slug);
    expect($new['read']['status'])->toBe('new-since')
        ->and($new['read']['unread_count'])->toBe(2);

    markRead($slug, ['post_number' => 1], '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();
    $unread = viewerStateForSlug(topicListFor('25f2b827-1f7f-fa7e-5a33-96421f54155f'), $slug);
    expect($unread['read']['status'])->toBe('unread')
        ->and($unread['read']['unread_count'])->toBe(1);

    markRead($slug, ['post_number' => 2], '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();
    expect(viewerStateForSlug(topicListFor('25f2b827-1f7f-fa7e-5a33-96421f54155f'), $slug))->toBeNull();
})->with(['normal', 'tracking', 'watching']);

it('batches the unread read-state queries — query count does not scale per topic', function (): void {
    // A one-topic page and a three-topic page must issue the SAME number of read-state
    // queries (watermarks + latest-post-counts + muted) — constant, not per-topic N+1.
    [$c1] = openReadTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', 'Topic 1');
    postReadReply($c1, 'post 2', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    // One IDENTICAL predicate for both runs: the three batched read-state statements —
    // the watermark lookup (chatom_forum_topic_user_state), the muted-topic lookup
    // (chatom_forum_subscriptions) and the grouped latest-post-count (post_count alias).
    $readStateCount = static fn (): int => collect(DB::getQueryLog())
        ->filter(fn (array $q): bool => str_contains($q['query'], 'chatom_forum_topic_user_state')
            || str_contains($q['query'], 'chatom_forum_subscriptions')
            || str_contains($q['query'], 'post_count'))
        ->count();

    // Count read-state queries for a ONE-topic page.
    DB::enableQueryLog();
    topicListFor('25f2b827-1f7f-fa7e-5a33-96421f54155f');
    $oneTopicQueries = $readStateCount();
    DB::disableQueryLog();
    DB::flushQueryLog();

    // Add two more topics with posts, then count again for a THREE-topic page.
    [$c2] = openReadTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', 'Topic 2');
    postReadReply($c2, 'post 2', '25f2b827-1f7f-fa7e-5a33-96421f54155f');
    [$c3] = openReadTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', 'Topic 3');
    postReadReply($c3, 'post 2', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    DB::flushQueryLog();
    DB::enableQueryLog();
    $threeTopicPage = topicListFor('25f2b827-1f7f-fa7e-5a33-96421f54155f');
    $threeTopicQueries = $readStateCount();
    DB::disableQueryLog();

    // The page genuinely carries three topics...
    expect(count($threeTopicPage->json('data')))->toBe(3)
        // ...yet the read-state query count is CONSTANT, not proportional to topic count.
        ->and($threeTopicQueries)->toBe($oneTopicQueries);
});

// ===========================================================================
// AC4 — SUBSCRIPTIONS CRUD
// ===========================================================================

it('creates a topic subscription with a level (201) and lists it', function (): void {
    [$channelId] = openReadTopic();

    $created = test()->postJson(readUrl('subscriptions.store'), [
        'target_type' => ForumSubscriptionTarget::Topic->value,
        'target_id' => $channelId,
        'level' => ForumSubscriptionLevel::Watching->value,
    ], readHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))->assertCreated();

    $created->assertJsonPath('data.member.id', '25f2b827-1f7f-fa7e-5a33-96421f54155f')
        ->assertJsonPath('data.target_type', 'topic')
        ->assertJsonPath('data.target_id', $channelId)
        ->assertJsonPath('data.level', 'watching');

    expect(ForumSubscription::query()->count())->toBe(1);

    $list = test()->getJson(readUrl('subscriptions.index'), readHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))->assertOk();
    expect($list->json('data'))->toHaveCount(1)
        ->and($list->json('data.0.target_id'))->toBe($channelId)
        ->and($list->json('data.0.level'))->toBe('watching');
});

it('creates a category subscription', function (): void {
    $category = makeReadCategory('general');

    test()->postJson(readUrl('subscriptions.store'), [
        'target_type' => ForumSubscriptionTarget::Category->value,
        'target_id' => (string) $category->id,
        'level' => ForumSubscriptionLevel::Tracking->value,
    ], readHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))
        ->assertCreated()
        ->assertJsonPath('data.target_type', 'category')
        ->assertJsonPath('data.level', 'tracking');
});

it('creates a tag subscription', function (): void {
    $tag = makeReadTag('bug');

    test()->postJson(readUrl('subscriptions.store'), [
        'target_type' => ForumSubscriptionTarget::Tag->value,
        'target_id' => (string) $tag->id,
        'level' => ForumSubscriptionLevel::Normal->value,
    ], readHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))
        ->assertCreated()
        ->assertJsonPath('data.target_type', 'tag')
        ->assertJsonPath('data.level', 'normal');
});

it('updates the level via PUT keyed on the unique target (200)', function (): void {
    [$channelId] = openReadTopic();

    test()->postJson(readUrl('subscriptions.store'), [
        'target_type' => ForumSubscriptionTarget::Topic->value,
        'target_id' => $channelId,
        'level' => ForumSubscriptionLevel::Normal->value,
    ], readHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))->assertCreated();

    test()->putJson(readUrl('subscriptions.update'), [
        'target_type' => ForumSubscriptionTarget::Topic->value,
        'target_id' => $channelId,
        'level' => ForumSubscriptionLevel::Watching->value,
    ], readHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))
        ->assertOk()
        ->assertJsonPath('data.level', 'watching');

    // The level switched in place — still exactly one row.
    expect(ForumSubscription::query()->count())->toBe(1)
        ->and(ForumSubscription::query()->first()->level)->toBe(ForumSubscriptionLevel::Watching);
});

it('deletes a subscription (204) and it disappears from the list', function (): void {
    [$channelId] = openReadTopic();

    test()->postJson(readUrl('subscriptions.store'), [
        'target_type' => ForumSubscriptionTarget::Topic->value,
        'target_id' => $channelId,
        'level' => ForumSubscriptionLevel::Watching->value,
    ], readHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))->assertCreated();

    test()->deleteJson(readUrl('subscriptions.destroy'), [
        'target_type' => ForumSubscriptionTarget::Topic->value,
        'target_id' => $channelId,
    ], readHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))->assertNoContent();

    expect(ForumSubscription::query()->count())->toBe(0);

    $list = test()->getJson(readUrl('subscriptions.index'), readHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))->assertOk();
    expect($list->json('data'))->toHaveCount(0);
});

it('is idempotent on delete: removing an absent subscription still 204s', function (): void {
    [$channelId] = openReadTopic();

    test()->deleteJson(readUrl('subscriptions.destroy'), [
        'target_type' => ForumSubscriptionTarget::Topic->value,
        'target_id' => $channelId,
    ], readHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))->assertNoContent();

    expect(ForumSubscription::query()->count())->toBe(0);
});

it('is UNIQUE per (member, target): a second create updates rather than duplicates', function (): void {
    [$channelId] = openReadTopic();

    test()->postJson(readUrl('subscriptions.store'), [
        'target_type' => ForumSubscriptionTarget::Topic->value,
        'target_id' => $channelId,
        'level' => ForumSubscriptionLevel::Normal->value,
    ], readHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))->assertCreated();

    // A second POST for the SAME target upserts the same row (200, not a second insert).
    test()->postJson(readUrl('subscriptions.store'), [
        'target_type' => ForumSubscriptionTarget::Topic->value,
        'target_id' => $channelId,
        'level' => ForumSubscriptionLevel::Tracking->value,
    ], readHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))
        ->assertOk()
        ->assertJsonPath('data.level', 'tracking');

    expect(ForumSubscription::query()->count())->toBe(1)
        ->and(ForumSubscription::query()->first()->level)->toBe(ForumSubscriptionLevel::Tracking);

    // The DB constraint backing the upsert: unique (member_type, member_id, target_type, target_id).
    $indexes = Schema::getIndexes((new ForumSubscription)->getTable());
    $unique = collect($indexes)->first(
        fn (array $index): bool => $index['unique']
            && ! ($index['primary'] ?? false)
            && collect($index['columns'])->sort()->values()->all() === ['member_id', 'member_type', 'target_id', 'target_type'],
    );

    expect($unique)->not->toBeNull();
});

it('scopes the subscription list to the acting member', function (): void {
    [$channelId] = openReadTopic();

    // owner-1 subscribes; viewer-b does not.
    test()->postJson(readUrl('subscriptions.store'), [
        'target_type' => ForumSubscriptionTarget::Topic->value,
        'target_id' => $channelId,
        'level' => ForumSubscriptionLevel::Watching->value,
    ], readHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))->assertCreated();

    $ownersList = test()->getJson(readUrl('subscriptions.index'), readHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))->assertOk();
    $othersList = test()->getJson(readUrl('subscriptions.index'), readHeaders('0e3d4925-8847-312f-1e15-4a2d0100e559'))->assertOk();

    expect($ownersList->json('data'))->toHaveCount(1)
        ->and($othersList->json('data'))->toHaveCount(0);
});

it('422s a subscription on an unknown topic target', function (): void {
    test()->postJson(readUrl('subscriptions.store'), [
        'target_type' => ForumSubscriptionTarget::Topic->value,
        'target_id' => '8651e864-d92d-47d0-806f-e850981cc85f',
        'level' => ForumSubscriptionLevel::Watching->value,
    ], readHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))
        ->assertStatus(422)
        ->assertJsonFragment(['pointer' => '#/target_id']);

    expect(ForumSubscription::query()->count())->toBe(0);
});

it('422s a subscription on an unknown category target', function (string $targetId): void {
    test()->postJson(readUrl('subscriptions.store'), [
        'target_type' => ForumSubscriptionTarget::Category->value,
        'target_id' => $targetId,
        'level' => ForumSubscriptionLevel::Watching->value,
    ], readHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))
        ->assertStatus(422)
        ->assertJsonFragment(['pointer' => '#/target_id']);

    expect(ForumSubscription::query()->count())->toBe(0);
})->with(['absent key' => '4a465d3b-2aad-f57d-5d0e-07e5f5be873b', 'not a key' => 'a/b']);

it('422s a subscription on an unknown tag target', function (string $targetId): void {
    test()->postJson(readUrl('subscriptions.store'), [
        'target_type' => ForumSubscriptionTarget::Tag->value,
        'target_id' => $targetId,
        'level' => ForumSubscriptionLevel::Watching->value,
    ], readHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))
        ->assertStatus(422)
        ->assertJsonFragment(['pointer' => '#/target_id']);

    expect(ForumSubscription::query()->count())->toBe(0);
})->with(['absent key' => 'ed62cb50-9839-9a86-d8cf-470ba458930b', 'not a key' => '01']);

it('422s a topic subscription from a non-member of the topic channel', function (): void {
    [$channelId] = openReadTopic();

    // outsider is not a member — cannot watch a topic they may not see.
    test()->postJson(readUrl('subscriptions.store'), [
        'target_type' => ForumSubscriptionTarget::Topic->value,
        'target_id' => $channelId,
        'level' => ForumSubscriptionLevel::Watching->value,
    ], readHeaders('bed945e0-718a-8762-91b2-2dd13f70586a'))
        ->assertStatus(422)
        ->assertJsonFragment(['pointer' => '#/target_id']);

    expect(ForumSubscription::query()->count())->toBe(0);
});

it('422s an unknown level value at validation', function (): void {
    [$channelId] = openReadTopic();

    test()->postJson(readUrl('subscriptions.store'), [
        'target_type' => ForumSubscriptionTarget::Topic->value,
        'target_id' => $channelId,
        'level' => 'bogus',
    ], readHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))
        ->assertStatus(422)
        ->assertJsonFragment(['pointer' => '#/level']);
});

it('401s the subscription routes when no actor can be resolved', function (): void {
    [$channelId] = openReadTopic();

    test()->getJson(readUrl('subscriptions.index'))->assertStatus(401);
    test()->postJson(readUrl('subscriptions.store'), [
        'target_type' => ForumSubscriptionTarget::Topic->value,
        'target_id' => $channelId,
        'level' => ForumSubscriptionLevel::Watching->value,
    ])->assertStatus(401);
});

// ===========================================================================
// AC5 — no per-message read rows, no fan-out writes
// ===========================================================================

it('writes a SINGLE watermark row per topic — never a row per post', function (): void {
    [$channelId, , $slug] = openReadTopic();

    // Build a topic with several posts, then read them one ordinal at a time.
    postReadReply($channelId, 'post 2', '25f2b827-1f7f-fa7e-5a33-96421f54155f');
    postReadReply($channelId, 'post 3', '25f2b827-1f7f-fa7e-5a33-96421f54155f');
    postReadReply($channelId, 'post 4', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    markRead($slug, ['post_number' => 1], '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();
    markRead($slug, ['post_number' => 2], '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();
    markRead($slug, ['post_number' => 3], '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();
    markRead($slug, ['post_number' => 4], '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    // Four reads across four posts still leave ONE watermark row — read-tracking is a
    // single high-watermark per (member, topic), not a per-post read-state.
    expect(ForumTopicUserState::query()->count())->toBe(1)
        ->and((int) ForumTopicUserState::query()->value('last_seen_post_number'))->toBe(4);
});

it('does not fan out subscription rows on a read — reading writes no subscription', function (): void {
    [$channelId, , $slug] = openReadTopic();
    postReadReply($channelId, 'post 2', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    seatReader($channelId, '0e3d4925-8847-312f-1e15-4a2d0100e559', MemberRole::Member);

    // Two distinct members read the topic.
    markRead($slug, ['post_number' => 2], '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();
    markRead($slug, ['post_number' => 2], '0e3d4925-8847-312f-1e15-4a2d0100e559')->assertOk();

    // A read produces exactly one watermark row per reader and NO subscription rows
    // (no fan-out writes into chatom_forum_subscriptions).
    expect(ForumTopicUserState::query()->count())->toBe(2)
        ->and(ForumSubscription::query()->count())->toBe(0);
});
