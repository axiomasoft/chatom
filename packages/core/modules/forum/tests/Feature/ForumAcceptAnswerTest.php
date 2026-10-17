<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Members\Enums\MemberRole;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;

/**
 * Slice forum-5 (accepted answer) end-to-end against the real registered route
 * (POST /forum/topics/{slug}/accept = chatom.forum.topics.accept) and the read path
 * (GET /forum/topics/{slug}) on SQLite + Null drivers.
 *
 * Drives the full vertical: ForumTopicAuthorization::canAcceptAnswer (member + the
 * AcceptAnswer grant of the forum_topic matrix), AcceptAnswerAction's belonging guard
 * (a post must live in the topic's own channel — a foreign one is a 404, like an unknown id), the single
 * accepted-answer pointer stamped by ForumTopicStoreRepository::acceptAnswer
 * (accepted_message_id + accepted_at + accepted_by_member_id + needs_rerank), and the
 * show() merge that flags the accepted post with extra.is_accepted WITHOUT clobbering
 * the co-resident extra.vote block.
 *
 * Actor wiring mirrors ForumVoteTest: a header-driven ActorProvider bound via
 * config('chatom.user.resolver') resolves the acting Actor from X-Chatom-Actor.
 * openAnswerTopic() seats its author as Owner (the store path seats the creator);
 * extra accepters are seated explicitly in the forum space roster.
 */
uses(RefreshDatabase::class);

// ---------------------------------------------------------------------------
// Test actor wiring — a header-driven ActorProvider bound via config
// ---------------------------------------------------------------------------

function acceptActor(string|int $id): Actor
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

            return $id === null || $id === '' ? null : acceptActor($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return acceptActor($id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);

    // Keep the side-effect pipes silent on Null transports.
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

afterEach(function (): void {
    // postAnswerReply advances the clock past the slow-mode floor; reset it so the
    // fixed test time never leaks into the next test.
    Carbon::setTestNow();
});

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/**
 * @return array<string, string>
 */
function acceptHeaders(string|int $actorId): array
{
    return ['X-Chatom-Actor' => (string) $actorId];
}

function acceptUrl(string $name, array $parameters = []): string
{
    return route('chatom.forum.'.$name, $parameters);
}

/**
 * Open a topic over HTTP and return [channelId, firstMessageId, slug].
 *
 * @return array{0: string, 1: string, 2: string}
 */
function openAnswerTopic(string|int $authorId = '25f2b827-1f7f-fa7e-5a33-96421f54155f', string $title = 'Answer Topic'): array
{
    $created = test()->postJson(
        acceptUrl('topics.store'),
        ['title' => $title, 'body' => 'first post'],
        acceptHeaders($authorId),
    )->assertCreated();

    return [
        (string) $created->json('data.channel_id'),
        (string) $created->json('data.first_message_id'),
        (string) $created->json('data.slug'),
    ];
}

/**
 * Seat an actor on a channel with the given role in the forum space roster so the
 * accept gate (membership + AcceptAnswer grant) reads it.
 */
function seatAccepter(string $channelId, string|int $actorId, MemberRole $role = MemberRole::Member): void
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
 * Post an extra reply into a forum channel and return its message id. The forum_topic
 * type carries a 5s slow-mode floor, so each reply advances the clock past it (the
 * same technique ForumVoteTest uses for its extra posts).
 */
function postAnswerReply(string $channelId, string $body, string|int $actorId): string
{
    Carbon::setTestNow(now()->addSeconds(10));

    $reply = test()->postJson(
        route('chatom.messages.store', ['channel' => $channelId]),
        ['body' => $body, 'space' => 'forum'],
        acceptHeaders($actorId),
    )->assertCreated();

    return (string) $reply->json('data.id');
}

/**
 * Accept a post as the topic's answer over HTTP.
 */
function acceptAnswer(string $slug, string $messageId, string|int $actorId): TestResponse
{
    return test()->postJson(
        acceptUrl('topics.accept', ['slug' => $slug]),
        ['message_id' => $messageId],
        acceptHeaders($actorId),
    );
}

// ===========================================================================
// route registration
// ===========================================================================

it('registers the forum accept-answer route under the chatom prefix', function (): void {
    expect(acceptUrl('topics.accept', ['slug' => 'a-topic']))
        ->toContain('forum/topics/a-topic/accept');
});

// ===========================================================================
// AC1 — accept a valid post: pointer + timestamp + accepter are stamped
// ===========================================================================

it('stamps the accepted-answer pointer, timestamp and accepter on a valid post', function (): void {
    [$channelId, $firstMessageId, $slug] = openAnswerTopic();

    $reply = postAnswerReply($channelId, 'a helpful answer', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    $response = acceptAnswer($slug, $reply, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    // The response resource carries the single pointer, who accepted and when.
    $response->assertJsonPath('data.accepted_message_id', $reply)
        ->assertJsonPath('data.accepted_by.id', '25f2b827-1f7f-fa7e-5a33-96421f54155f');
    expect($response->json('data.accepted_at'))->not->toBeNull();

    // ...and the reloaded topic row matches.
    $topic = ForumTopic::query()->findOrFail($channelId);
    expect((string) $topic->accepted_message_id)->toBe($reply)
        ->and((string) $topic->accepted_by_member_id)->toBe('25f2b827-1f7f-fa7e-5a33-96421f54155f')
        ->and($topic->accepted_at)->not->toBeNull();

    // Not the first post — the pointer went where we sent it.
    expect((string) $topic->accepted_message_id)->not->toBe($firstMessageId);
});

it('lets a seated member (holding the AcceptAnswer grant) accept an answer', function (): void {
    [$channelId, , $slug] = openAnswerTopic();

    $reply = postAnswerReply($channelId, 'member answer', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    // A plain Member holds AcceptAnswer in the default forum_topic matrix.
    seatAccepter($channelId, '717982dd-6ff5-72fd-8e4c-2d9ceb205148', MemberRole::Member);

    acceptAnswer($slug, $reply, '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertOk()
        ->assertJsonPath('data.accepted_message_id', $reply)
        ->assertJsonPath('data.accepted_by.id', '717982dd-6ff5-72fd-8e4c-2d9ceb205148');
});

it('accepts an answer from an actor whose id is not a membership row key', function (string|int $actorId): void {
    [$channelId, $messageId, $slug] = openAnswerTopic($actorId);

    acceptAnswer($slug, $messageId, $actorId)
        ->assertOk()
        ->assertJsonPath('data.accepted_message_id', $messageId)
        ->assertJsonPath('data.accepted_by.id', (string) $actorId);

    $topic = ForumTopic::query()->whereKey($channelId)->firstOrFail();
    expect($topic->accepted_by_member_id)->toBe((string) $actorId);
})->with([
    'integer Laravel user key' => [1],
    'opaque provider id' => ['host-account'],
]);

// ===========================================================================
// AC2 — authorization: non-member 404 (the topic is invisible), grant-lacking role 403, no-actor 401
// ===========================================================================

it('404s an accept from a non-member of the topic channel, like an unknown topic', function (): void {
    [$channelId, , $slug] = openAnswerTopic();

    $reply = postAnswerReply($channelId, 'answer', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    acceptAnswer($slug, $reply, 'bed945e0-718a-8762-91b2-2dd13f70586a')->assertStatus(404)->assertJsonPath('code', 'channel_not_found');

    // The pointer never moved.
    $topic = ForumTopic::query()->findOrFail($channelId);
    expect($topic->accepted_message_id)->toBeNull();
});

it('403s an accept from a member whose role lacks the AcceptAnswer grant', function (): void {
    [$channelId, , $slug] = openAnswerTopic();

    $reply = postAnswerReply($channelId, 'answer', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    // Guest is seated as a real member but the forum_topic matrix denies Guest
    // AcceptAnswer — proving the 403 is the grant path, not mere membership.
    seatAccepter($channelId, '9b3ebce4-2beb-cbf1-6b0b-8d456e243f5d', MemberRole::Guest);

    acceptAnswer($slug, $reply, '9b3ebce4-2beb-cbf1-6b0b-8d456e243f5d')->assertStatus(403);

    $topic = ForumTopic::query()->findOrFail($channelId);
    expect($topic->accepted_message_id)->toBeNull();
});

it('401s the accept route when no actor can be resolved', function (): void {
    [$channelId, , $slug] = openAnswerTopic();

    $reply = postAnswerReply($channelId, 'answer', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    test()->postJson(
        acceptUrl('topics.accept', ['slug' => $slug]),
        ['message_id' => $reply],
    )->assertStatus(401);
});

// ===========================================================================
// AC3 — ownership guard: a foreign message answers like an unknown one (404)
// ===========================================================================

it('404s accepting a message of another topic exactly like an unknown message id', function (): void {
    [, , $slugA] = openAnswerTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', 'Topic A');

    // A message that resolves fine but lives in a DIFFERENT channel.
    [$channelB, $firstB] = openAnswerTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', 'Topic B');
    $foreign = postAnswerReply($channelB, 'foreign post', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    $response = acceptAnswer($slugA, $foreign, '25f2b827-1f7f-fa7e-5a33-96421f54155f')
        ->assertStatus(404)
        ->assertJsonPath('code', 'message_not_found');
    $unknown = '0192f3a4-5b6c-7d8e-9f01-23456789abcd';
    $absent = acceptAnswer($slugA, $unknown, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertStatus(404);
    $shape = static fn (TestResponse $r, string $id): array => array_diff_key(json_decode(str_replace($id, '<id>', (string) $r->getContent()), true), ['request_id' => 0, 'trace_id' => 0]);
    expect($shape($response, $foreign))->toBe($shape($absent, $unknown));

    // Topic A's pointer stays clear — the foreign message never got stamped.
    $topicA = ForumTopic::query()->where('slug', $slugA)->firstOrFail();
    expect($topicA->accepted_message_id)->toBeNull();

    // Sanity: the foreign message was a real, resolvable message (the 404 is the
    // belonging guard answering like a missing id).
    expect($foreign)->not->toBe($firstB);
});

it('404s accepting a wholly unknown message id', function (): void {
    [$channelId, , $slug] = openAnswerTopic();

    acceptAnswer($slug, '478a8386-de95-2e6b-726d-6b893744e983', '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertStatus(404);

    $topic = ForumTopic::query()->findOrFail($channelId);
    expect($topic->accepted_message_id)->toBeNull();
});

// ===========================================================================
// AC4 — switch + idempotency: single pointer moves; re-accept is a no-op re-stamp
// ===========================================================================

it('moves the single pointer from A to B when a different post is accepted', function (): void {
    [$channelId, , $slug] = openAnswerTopic();

    $postA = postAnswerReply($channelId, 'answer A', '25f2b827-1f7f-fa7e-5a33-96421f54155f');
    $postB = postAnswerReply($channelId, 'answer B', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    acceptAnswer($slug, $postA, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    $afterA = ForumTopic::query()->findOrFail($channelId);
    expect((string) $afterA->accepted_message_id)->toBe($postA);

    // Accepting B switches the SINGLE pointer to B — there is no second acceptance.
    acceptAnswer($slug, $postB, '25f2b827-1f7f-fa7e-5a33-96421f54155f')
        ->assertOk()
        ->assertJsonPath('data.accepted_message_id', $postB);

    $afterB = ForumTopic::query()->findOrFail($channelId);
    expect((string) $afterB->accepted_message_id)->toBe($postB)
        ->and((string) $afterB->accepted_message_id)->not->toBe($postA);
});

it('re-accepting the same post is a no-op re-stamp keeping the one pointer', function (): void {
    [$channelId, , $slug] = openAnswerTopic();

    $post = postAnswerReply($channelId, 'the answer', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    acceptAnswer($slug, $post, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    // Re-accepting the SAME post keeps the single pointer and stays accepted.
    acceptAnswer($slug, $post, '25f2b827-1f7f-fa7e-5a33-96421f54155f')
        ->assertOk()
        ->assertJsonPath('data.accepted_message_id', $post);

    $topic = ForumTopic::query()->findOrFail($channelId);
    expect((string) $topic->accepted_message_id)->toBe($post)
        ->and($topic->accepted_at)->not->toBeNull();
});

// ===========================================================================
// AC5 — needs_rerank: accepting flips the topic's re-rank flag
// ===========================================================================

it('raises needs_rerank on the topic when an answer is accepted', function (): void {
    [$channelId, , $slug] = openAnswerTopic();

    $post = postAnswerReply($channelId, 'the answer', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    // Posting a reply already marks the topic for re-rank (forum-4: a new post is
    // signal). Clear the flag first so this test isolates that ACCEPTING an answer
    // re-raises it, not the reply that preceded it.
    ForumTopic::query()->whereKey($channelId)->update(['needs_rerank' => false]);
    expect(ForumTopic::query()->findOrFail($channelId)->needs_rerank)->toBeFalse();

    $response = acceptAnswer($slug, $post, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    $response->assertJsonPath('data.needs_rerank', true);
    expect(ForumTopic::query()->findOrFail($channelId)->needs_rerank)->toBeTrue();
});

// ===========================================================================
// AC6 — read path: extra.is_accepted flags the accepted post; extra.vote coexists
// ===========================================================================

it('flags the accepted post with extra.is_accepted on the read path and leaves the others false', function (): void {
    [$channelId, $firstMessageId, $slug] = openAnswerTopic();

    $reply = postAnswerReply($channelId, 'the accepted answer', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    acceptAnswer($slug, $reply, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    $page = test()->getJson(acceptUrl('topics.show', ['slug' => $slug]), acceptHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))
        ->assertOk();

    // Map each post's is_accepted flag by message id.
    $flags = collect($page->json('posts.data'))
        ->mapWithKeys(fn (array $post): array => [
            (string) $post['id'] => $post['extra']['is_accepted'] ?? null,
        ]);

    expect($flags->get($reply))->toBeTrue()
        ->and($flags->get($firstMessageId))->toBeFalse();
});

it('keeps extra.vote and extra.is_accepted co-resident on a post (the show merge does not clobber)', function (): void {
    [$channelId, $firstMessageId, $slug] = openAnswerTopic();

    // Cast a vote on the first post AND accept it — both blocks must survive the merge.
    test()->postJson(
        acceptUrl('messages.vote', ['id' => $firstMessageId]),
        ['value' => 1],
        acceptHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'),
    )->assertOk();

    acceptAnswer($slug, $firstMessageId, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    $page = test()->getJson(acceptUrl('topics.show', ['slug' => $slug]), acceptHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))
        ->assertOk();

    $post = collect($page->json('posts.data'))
        ->firstWhere('id', $firstMessageId);

    expect($post)->not->toBeNull();

    // extra.vote (shared aggregate) AND extra.is_accepted coexist on the SAME post —
    // the ForumPostVote + ForumPostAccepted merge in show() does not clobber either.
    expect($post['extra']['is_accepted'])->toBeTrue()
        ->and($post['extra']['vote']['up_count'])->toBe(1)
        ->and($post['extra']['vote']['score'])->toBe(1);
});
