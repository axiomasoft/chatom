<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Members\Enums\MemberRole;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * Slice forum-can-accept: the per-viewer can_accept capability surfaced on each post
 * of GET /forum/topics/{slug}, computed through the SAME evaluator the accept endpoint
 * enforces (ForumTopicAuthorization::canAcceptAnswer). End-to-end against the real
 * registered routes (GET topics.show, POST topics.accept) on SQLite + Null drivers.
 *
 * The guarantees under test:
 *   - can_accept is EXPLICIT (a boolean) when the viewer is a member (capabilities
 *     overlay present), equal to the topic-level canAcceptAnswer result;
 *   - the INVARIANT "never more permissive than enforcement": can_accept===true implies
 *     POST accept succeeds, and can_accept false/absent goes hand-in-hand with a 403;
 *   - a non-member's viewer_state stays SPARSE (no capabilities/can_accept at all);
 *   - channelId is now threaded into ViewerProjection.forPage, so forum posts also
 *     carry can_edit/can_delete matching the forum_topic grant matrix;
 *   - can_accept is a SINGLE evaluation per request — the show query count stays flat
 *     as the page grows (no per-post N+1).
 *
 * Grant-matrix facts (ForumServiceProvider::grants, forum_topic):
 *   - Owner / Moderator / Member : AcceptAnswer ✓ (and EditOwnMessage/DeleteOwnMessage ✓)
 *   - Guest                      : AcceptAnswer ✗ (only AddReaction)
 *   - Member                     : DeleteAnyMessage ✗ (delete is own-only)
 *
 * Actor wiring mirrors ForumAcceptAnswerTest / ForumVoteTest: a header-driven
 * ActorProvider bound via config('chatom.user.resolver') resolves the acting Actor
 * from X-Chatom-Actor. openCapTopic() seats its author as Owner (the store path seats
 * the creator); extra viewers are seated explicitly in the forum space roster.
 */
uses(RefreshDatabase::class);

// ---------------------------------------------------------------------------
// Test actor wiring — a header-driven ActorProvider bound via config
// ---------------------------------------------------------------------------

function capActor(string|int $id): Actor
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

            return $id === null || $id === '' ? null : capActor($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return capActor($id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);

    // Keep the side-effect pipes silent on Null transports.
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/**
 * @return array<string, string>
 */
function capHeaders(string|int $actorId): array
{
    return ['X-Chatom-Actor' => (string) $actorId];
}

function capUrl(string $name, array $parameters = []): string
{
    return route('chatom.forum.'.$name, $parameters);
}

/**
 * Open a topic over HTTP and return [channelId, firstMessageId, slug].
 *
 * @return array{0: string, 1: string, 2: string}
 */
function openCapTopic(string|int $authorId = '25f2b827-1f7f-fa7e-5a33-96421f54155f', string $title = 'Cap Topic'): array
{
    $created = test()->postJson(
        capUrl('topics.store'),
        ['title' => $title, 'body' => 'first post'],
        capHeaders($authorId),
    )->assertCreated();

    return [
        (string) $created->json('data.channel_id'),
        (string) $created->json('data.first_message_id'),
        (string) $created->json('data.slug'),
    ];
}

/**
 * Seat an actor on a topic channel with the given role in the forum space roster so
 * both the accept gate (membership + AcceptAnswer grant) and core's capabilities
 * overlay (memberOf) read it.
 */
function seatCapViewer(string $channelId, string|int $actorId, MemberRole $role = MemberRole::Member): void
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
 * type carries a 5s slow-mode floor, so each reply advances the clock past it.
 */
function postCapReply(string $channelId, string $body, string|int $actorId): string
{
    Carbon::setTestNow(now()->addSeconds(10));

    $reply = test()->postJson(
        route('chatom.messages.store', ['channel' => $channelId]),
        ['body' => $body, 'space' => 'forum'],
        capHeaders($actorId),
    )->assertCreated();

    return (string) $reply->json('data.id');
}

function showCapPage(string $slug, string|int $actorId): TestResponse
{
    return test()->getJson(capUrl('topics.show', ['slug' => $slug]), capHeaders($actorId))->assertOk();
}

function acceptCapAnswer(string $slug, string $messageId, string|int $actorId): TestResponse
{
    return test()->postJson(
        capUrl('topics.accept', ['slug' => $slug]),
        ['message_id' => $messageId],
        capHeaders($actorId),
    );
}

// ===========================================================================
// AC1 — a member WITH the AcceptAnswer grant: every post carries can_accept === true
// ===========================================================================

it('sets can_accept true on every post for a member granted AcceptAnswer', function (): void {
    [$channelId, $firstMessageId, $slug] = openCapTopic();

    $reply = postCapReply($channelId, 'an answer', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    // owner-1 is seated as Owner (creator) and holds AcceptAnswer.
    $page = showCapPage($slug, '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    $flags = collect($page->json('posts.data'))
        ->mapWithKeys(fn (array $post): array => [
            (string) $post['id'] => $post['viewer_state']['capabilities']['can_accept'] ?? null,
        ]);

    // Every post on the page carries can_accept === true (uniform, topic-level).
    expect($flags->get($firstMessageId))->toBeTrue()
        ->and($flags->get($reply))->toBeTrue()
        ->and($flags->count())->toBe(2);
});

it('sets can_accept true for a plain member holding the AcceptAnswer grant', function (): void {
    [$channelId, $firstMessageId, $slug] = openCapTopic();

    // A plain Member holds AcceptAnswer in the default forum_topic matrix.
    seatCapViewer($channelId, '717982dd-6ff5-72fd-8e4c-2d9ceb205148', MemberRole::Member);

    $entry = collect(showCapPage($slug, '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->json('posts.data'))
        ->firstWhere('id', $firstMessageId);

    expect($entry['viewer_state']['capabilities']['can_accept'])->toBeTrue();
});

// ===========================================================================
// AC2 — parity (grant-lacking member): no post has can_accept===true AND POST 403
// ===========================================================================

it('gives a grant-lacking member no can_accept and a 403 at the accept endpoint (parity)', function (): void {
    [$channelId, , $slug] = openCapTopic();

    $reply = postCapReply($channelId, 'an answer', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    // Guest is a real member but the forum_topic matrix denies Guest AcceptAnswer.
    seatCapViewer($channelId, '9b3ebce4-2beb-cbf1-6b0b-8d456e243f5d', MemberRole::Guest);

    // Capability side: no post carries can_accept === true (false or absent).
    $page = showCapPage($slug, '9b3ebce4-2beb-cbf1-6b0b-8d456e243f5d');

    foreach ($page->json('posts.data') as $post) {
        $canAccept = $post['viewer_state']['capabilities']['can_accept'] ?? false;
        expect($canAccept)->not->toBeTrue();
    }

    // Enforcement side: the SAME viewer is 403 at POST accept — capability and
    // enforcement agree (the affordance would never point where accept fails).
    acceptCapAnswer($slug, $reply, '9b3ebce4-2beb-cbf1-6b0b-8d456e243f5d')->assertStatus(403);
});

// ===========================================================================
// AC3 — parity (granted member): can_accept true <=> POST accept succeeds
// ===========================================================================

it('confirms a granted members can_accept true implies POST accept succeeds (parity)', function (): void {
    [$channelId, , $slug] = openCapTopic();

    $reply = postCapReply($channelId, 'an answer', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    seatCapViewer($channelId, '717982dd-6ff5-72fd-8e4c-2d9ceb205148', MemberRole::Member);

    // Capability true...
    $entry = collect(showCapPage($slug, '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->json('posts.data'))
        ->firstWhere('id', $reply);
    expect($entry['viewer_state']['capabilities']['can_accept'])->toBeTrue();

    // ...therefore the endpoint allows the accept.
    acceptCapAnswer($slug, $reply, '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertOk()
        ->assertJsonPath('data.accepted_message_id', $reply)
        ->assertJsonPath('data.accepted_by.id', '717982dd-6ff5-72fd-8e4c-2d9ceb205148');
});

// ===========================================================================
// AC4 — non-member: never sees can_accept AND POST 404 (parity for the non-member).
//
// In the forum's default visibility model the topic channel is member-gated, so a
// non-member gets 404 at GET show() outright — they receive NO payload at all, which
// is strictly stronger than a sparse viewer_state (they can never observe can_accept).
// Enforcement agrees at POST accept. If a public-visibility mode is ever added, a
// visible-but-non-member viewer must still see viewer_state WITHOUT a capabilities/
// can_accept overlay (mergeCanAccept never fabricates a capabilities block); that
// deeper sparse-overlay assertion is exercised at the projection unit level in
// ViewerProjectionCapabilitiesTest ("omits capabilities for a viewer who is not a
// member of the channel").
// ===========================================================================

it('hides the topic from a non-member: read and accept both 404 — parity, no can_accept exposed', function (): void {
    [$channelId, , $slug] = openCapTopic();

    $reply = postCapReply($channelId, 'an answer', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    // Read side: a non-member of the topic channel cannot even view the page, so
    // can_accept is never surfaced to them.
    test()->getJson(capUrl('topics.show', ['slug' => $slug]), capHeaders('dfda0d32-069b-96bf-6c4e-a352feffd1b2'))
        ->assertStatus(404)->assertJsonPath('code', 'channel_not_found');

    // Enforcement agrees: a non-member cannot accept.
    acceptCapAnswer($slug, $reply, 'dfda0d32-069b-96bf-6c4e-a352feffd1b2')->assertStatus(404)->assertJsonPath('code', 'channel_not_found');
});

// ===========================================================================
// AC5 — channelId threaded: forum posts carry can_edit/can_delete per the grant matrix
// ===========================================================================

it('carries can_edit/can_delete on forum posts matching the forum_topic grant matrix (owner vs foreign post)', function (): void {
    [$channelId, $ownPost, $slug] = openCapTopic();

    // A plain member seated on the topic; the owner's first post is FOREIGN to them.
    seatCapViewer($channelId, '717982dd-6ff5-72fd-8e4c-2d9ceb205148', MemberRole::Member);
    $memberPost = postCapReply($channelId, 'member reply', '717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    $byId = collect(showCapPage($slug, '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->json('posts.data'))
        ->keyBy('id');

    // OWN post: Member holds EditOwnMessage + DeleteOwnMessage -> both true.
    $ownCaps = $byId->get($memberPost)['viewer_state']['capabilities'];
    expect($ownCaps['can_edit'])->toBeTrue()
        ->and($ownCaps['can_delete'])->toBeTrue();

    // FOREIGN post (owner's first post): edit is own-only -> false; Member has no
    // DeleteAnyMessage grant -> can_delete false.
    $foreignCaps = $byId->get($ownPost)['viewer_state']['capabilities'];
    expect($foreignCaps['can_edit'])->toBeFalse()
        ->and($foreignCaps['can_delete'])->toBeFalse();
});

// ===========================================================================
// AC6 — single evaluation: the show query count stays flat as the page grows
// (can_accept is NOT a per-post authorization query — no N+1).
// ===========================================================================

it('keeps the show query count flat as the page grows (can_accept is one evaluation, no N+1)', function (): void {
    [$channelId, , $slug] = openCapTopic();

    // owner-1 (Owner, granted AcceptAnswer) reads the page. A small page first.
    postCapReply($channelId, 's-1', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    DB::flushQueryLog();
    DB::enableQueryLog();
    $small = showCapPage($slug, '25f2b827-1f7f-fa7e-5a33-96421f54155f');
    $smallCount = count(DB::getQueryLog());
    DB::disableQueryLog();
    DB::flushQueryLog();

    // Grow the page with several more posts (still one topic/channel).
    foreach (range(1, 6) as $i) {
        postCapReply($channelId, "b-{$i}", '25f2b827-1f7f-fa7e-5a33-96421f54155f');
    }

    DB::flushQueryLog();
    DB::enableQueryLog();
    $large = showCapPage($slug, '25f2b827-1f7f-fa7e-5a33-96421f54155f');
    $largeCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    // The page genuinely grew...
    expect(count($large->json('posts.data')))->toBeGreaterThan(count($small->json('posts.data')))
        // ...yet the total query count is constant — can_accept is evaluated ONCE per
        // request (single canAcceptAnswer call reused for the whole page), and the
        // capabilities overlay reuses the one shared membership cursor.
        ->and($largeCount)->toBe($smallCount);
});
