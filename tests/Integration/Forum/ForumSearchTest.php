<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Search\Internal\Models\ForumSearchDocument;
use Chatom\Forum\Taxonomy\Internal\Models\ForumCategory;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTag;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Http\Internal\Contract\HistoryCursor;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;

/**
 * Slice forum-8 (portable forum search) end-to-end against the real registered route
 * (GET /forum/search = chatom.forum.search) plus the projection listener
 * (ProjectSearchDocument on MessageSent/MessageEdited/MessageDeleted) on SQLite + Null
 * drivers. SQLite exercises the portable LIKE read path; the pgsql tsvector/relevance
 * path is pg-only and not testable here (it degrades to the recent cursor page).
 *
 * Actor wiring mirrors ForumModerationTest / ForumAcceptAnswerTest: a header-driven
 * ActorProvider registered via config('chatom.actors.providers') resolves the acting Actor
 * from X-Chatom-Actor. openSearchTopic() seats its author as Owner (the store path
 * seats the creator, who therefore holds DeleteAnyMessage — the moderator seat and the
 * hide capability); extra actors are seated explicitly.
 *
 * Covers the acceptance areas:
 *   1. PROJECTION — a forum topic/reply materialises a chatom_forum_search_document row
 *      (body_text = derived plaintext + facet columns); a chat (default-space) message
 *      does NOT; an edit re-projects body_text; a delete drops the doc.
 *   2. QUERY q — ?q matches on body (LIKE), excludes non-matching, empty q = facet-only.
 *   3. FACETS — ?category / ?tag / ?author each narrow and compose with q.
 *   4. SOLVED — ?solved and the accepted badge are derived at query time from a LEFT
 *      JOIN to chatom_forum_topics (accepted_message_id), NOT a stored is_accepted
 *      column, so a topic solved AFTER projection (accept, no re-projection) IS returned
 *      by ?solved=1 and its accepted post's badge is true; switching the accepted answer
 *      flips the badge to the new post.
 *   5. VISIBILITY — a moderator-hidden post is excluded from a normal viewer's results.
 *   6. CURSOR — default sort=recent is cursor-paginated and stable across >=2 pages.
 */
uses(RefreshDatabase::class);

it('matches literal percent underscore escape marker and backslash in substring search', function (): void {
    if (app('db')->connection()->getDriverName() === 'pgsql') {
        $this->markTestSkipped('This checks the non-PostgreSQL substring fallback.');
    }

    [, $literal] = openSearchTopic(body: 'rate 50% file_name wow! path\\leaf');
    openSearchTopic(body: 'rate 500 fileXname wow pathleaf');

    foreach (['50%', 'file_name', 'wow!', 'path\\leaf'] as $term) {
        $response = fsearchRun(['q' => $term])->assertOk();
        expect(fsearchResultIds($response))->toBe([$literal]);
    }
});

// ---------------------------------------------------------------------------
// Test actor wiring — a header-driven ActorProvider bound via config
// ---------------------------------------------------------------------------

function fsearchActor(string|int $id): Actor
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

            return $id === null || $id === '' ? null : fsearchActor($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return fsearchActor($id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);

    // Keep the side-effect pipes silent on Null transports.
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

afterEach(function (): void {
    // Replies advance the clock past the slow-mode floor; reset it so the fixed test
    // time never leaks into the next test.
    Carbon::setTestNow();
});

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/**
 * @return array<string, string>
 */
function fsearchHeaders(string|int $actorId): array
{
    return ['X-Chatom-Actor' => (string) $actorId];
}

function fsearchUrl(string $name, array $parameters = []): string
{
    return route('chatom.forum.'.$name, $parameters);
}

/**
 * Run GET /forum/search with the given query params (as an actor).
 *
 * @param  array<string, mixed>  $params
 */
function fsearchRun(array $params = [], string|int $actorId = FSEARCH_READER): TestResponse
{
    return test()->getJson(fsearchUrl('search').'?'.http_build_query($params), fsearchHeaders($actorId));
}

/** The default searcher: seated as a plain member on every topic openSearchTopic() opens, so it may view them. */
const FSEARCH_READER = '16f527f2-2123-88d1-43c3-d92dbc38ddc2';

/**
 * Open a topic over HTTP and return [channelId, firstMessageId, slug]. The author is
 * seated as Owner by the store path, so it holds DeleteAnyMessage (the hide capability);
 * the default searcher is seated as a member, since search only returns visible topics.
 *
 * @param  array<string, mixed>  $extra  extra store payload (category, tags[])
 * @return array{0: string, 1: string, 2: string}
 */
function openSearchTopic(string|int $authorId = '25f2b827-1f7f-fa7e-5a33-96421f54155f', string $title = 'Search Topic', string $body = 'first post', array $extra = []): array
{
    $created = test()->postJson(
        fsearchUrl('topics.store'),
        array_merge(['title' => $title, 'body' => $body], $extra),
        fsearchHeaders($authorId),
    )->assertCreated();
    seatSearchMember((string) $created->json('data.channel_id'), FSEARCH_READER);

    return [
        (string) $created->json('data.channel_id'),
        (string) $created->json('data.first_message_id'),
        (string) $created->json('data.slug'),
    ];
}

/**
 * Seat an actor on a forum channel with the given role so the moderation / accept gates
 * read it.
 */
function seatSearchMember(string $channelId, string|int $actorId, MemberRole $role = MemberRole::Member): void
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
function searchReply(string $channelId, string $body, string|int $actorId): string
{
    Carbon::setTestNow(now()->addSeconds(10));

    $reply = test()->postJson(
        route('chatom.messages.store', ['channel' => $channelId]),
        ['body' => $body, 'space' => 'forum'],
        fsearchHeaders($actorId),
    )->assertCreated();

    return (string) $reply->json('data.id');
}

function searchEdit(string $messageId, string $body, string|int $actorId): TestResponse
{
    $revision = ForumMessage::query()->find($messageId)?->revision;

    return test()->patchJson(
        route('chatom.messages.update', ['message' => $messageId]),
        [
            'body' => $body,
            'space' => 'forum',
            'revision' => is_numeric($revision) ? (int) $revision : 1,
        ],
        fsearchHeaders($actorId),
    );
}

function searchDelete(string $messageId, string|int $actorId): TestResponse
{
    $revision = ForumMessage::query()->find($messageId)?->revision;

    return test()->deleteJson(
        route('chatom.messages.destroy', ['message' => $messageId]).'?space=forum',
        ['revision' => is_numeric($revision) ? (int) $revision : 1],
        fsearchHeaders($actorId),
    );
}

function hideSearchPost(string $messageId, string|int $actorId): TestResponse
{
    $revision = ForumMessage::query()->find($messageId)?->revision;

    return test()->postJson(
        fsearchUrl('messages.hide', ['id' => $messageId]),
        ['revision' => is_numeric($revision) ? (int) $revision : 1],
        fsearchHeaders($actorId),
    );
}

function acceptSearchAnswer(string $slug, string $messageId, string|int $actorId): TestResponse
{
    return test()->postJson(
        fsearchUrl('topics.accept', ['slug' => $slug]),
        ['message_id' => $messageId],
        fsearchHeaders($actorId),
    );
}

/**
 * @return list<string>
 */
function fsearchResultIds(TestResponse $response): array
{
    return collect($response->json('data'))->pluck('message_id')->map(fn ($id): string => (string) $id)->all();
}

/**
 * Map each returned message_id to its is_accepted badge — so a test can assert the badge
 * of a specific post reflects the topic's current accepted answer.
 *
 * @return array<string, bool>
 */
function badgesByMessageId(TestResponse $response): array
{
    return collect($response->json('data'))
        ->mapWithKeys(fn (array $hit): array => [(string) $hit['message_id'] => (bool) $hit['is_accepted']])
        ->all();
}

function makeSearchCategory(string $slug): ForumCategory
{
    return ForumCategory::query()->create([
        'slug' => $slug,
        'title' => ucfirst($slug),
        'position' => 0,
    ]);
}

function makeSearchTag(string $slug): ForumTag
{
    return ForumTag::query()->create([
        'slug' => $slug,
        'title' => ucfirst($slug),
        'type' => 'facet',
        'is_restricted' => false,
    ]);
}

// ===========================================================================
// route registration
// ===========================================================================

it('registers the forum search route under the chatom prefix', function (): void {
    expect(fsearchUrl('search'))->toContain('forum/search');
});

// ===========================================================================
// AC1 — PROJECTION
// ===========================================================================

it('projects a search document for a forum topic first post', function (): void {
    $category = makeSearchCategory('general');
    makeSearchTag('help');

    [$channelId, $firstMessageId] = openSearchTopic(
        body: 'projected forum body',
        extra: ['category' => 'general', 'tags' => ['help']],
    );

    $doc = ForumSearchDocument::query()->whereKey($firstMessageId)->first();

    expect($doc)->not->toBeNull()
        ->and((string) $doc->message_id)->toBe($firstMessageId)
        ->and((string) $doc->channel_id)->toBe($channelId)
        ->and((string) $doc->author_id)->toBe('25f2b827-1f7f-fa7e-5a33-96421f54155f')
        ->and((string) $doc->category_id)->toBe((string) $category->id)
        ->and($doc->body_text)->toBe('projected forum body');
});

it('projects a search document for a forum reply', function (): void {
    [$channelId] = openSearchTopic();

    $reply = searchReply($channelId, 'a reply body to index', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    $doc = ForumSearchDocument::query()->whereKey($reply)->first();

    expect($doc)->not->toBeNull()
        ->and((string) $doc->channel_id)->toBe($channelId)
        ->and($doc->body_text)->toBe('a reply body to index');
});

it('does NOT project a search document for a chat (default-space) message', function (): void {
    $channel = Channel::query()->create([
        'type' => 'messaging',
        'name' => null,
        'created_by_type' => 'user', 'created_by_id' => 'e703445c-3aee-58c3-a7c3-034b500d742a',
    ]);

    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => 'e703445c-3aee-58c3-a7c3-034b500d742a',
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    // Post a message through the same core store path but on the DEFAULT space
    // (no space param) — the forum-scoped listener must ignore it.
    $response = test()->postJson(
        route('chatom.messages.store', ['channel' => $channel->getKey()]),
        ['body' => 'a plain message'],
        fsearchHeaders('e703445c-3aee-58c3-a7c3-034b500d742a'),
    )->assertCreated();

    $messageId = (string) $response->json('data.id');

    expect(ForumSearchDocument::query()->whereKey($messageId)->exists())->toBeFalse()
        ->and(ForumSearchDocument::query()->count())->toBe(0);
});

it('re-projects body_text when a post is edited', function (): void {
    [, $firstMessageId] = openSearchTopic(body: 'original body text');

    expect((string) ForumSearchDocument::query()->whereKey($firstMessageId)->value('body_text'))
        ->toBe('original body text');

    searchEdit($firstMessageId, 'edited body text', '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    expect((string) ForumSearchDocument::query()->whereKey($firstMessageId)->value('body_text'))
        ->toBe('edited body text');
});

it('drops the search document when a post is deleted', function (): void {
    [$channelId] = openSearchTopic();

    $reply = searchReply($channelId, 'reply to be deleted', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    expect(ForumSearchDocument::query()->whereKey($reply)->exists())->toBeTrue();

    searchDelete($reply, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertNoContent();

    expect(ForumSearchDocument::query()->whereKey($reply)->exists())->toBeFalse();
});

// ===========================================================================
// AC2 — QUERY q (LIKE path on SQLite)
// ===========================================================================

it('returns only posts whose body matches the q term', function (): void {
    [$channelId] = openSearchTopic(body: 'the alpha keyword post');
    $match = searchReply($channelId, 'another alpha mention here', '25f2b827-1f7f-fa7e-5a33-96421f54155f');
    $nonMatch = searchReply($channelId, 'completely unrelated body', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    $ids = fsearchResultIds(fsearchRun(['q' => 'alpha'])->assertOk());

    expect($ids)->toContain($match)
        ->and($ids)->not->toContain($nonMatch);
});

it('matches the q term case-insensitively', function (): void {
    [, $firstMessageId] = openSearchTopic(body: 'MixedCase Needle');

    $ids = fsearchResultIds(fsearchRun(['q' => 'needle'])->assertOk());

    expect($ids)->toContain($firstMessageId);
});

it('returns an empty result for a q term that matches nothing', function (): void {
    openSearchTopic(body: 'nothing relevant here');

    $ids = fsearchResultIds(fsearchRun(['q' => 'zzzznomatch'])->assertOk());

    expect($ids)->toBe([]);
});

it('treats a whitespace-only q as absent — a facet-only scan over the whole forum set', function (): void {
    [, $firstMessageId] = openSearchTopic(body: 'anything at all');

    // Whitespace q trims to empty -> no term filter -> the whole forum-scoped set.
    $ids = fsearchResultIds(fsearchRun(['q' => '   '])->assertOk());

    expect($ids)->toContain($firstMessageId);
});

// ===========================================================================
// AC3 — FACETS (category / tag / author) + composition with q
// ===========================================================================

it('narrows results by the ?category facet', function (): void {
    makeSearchCategory('alpha-cat');
    makeSearchCategory('beta-cat');

    [, $inAlpha] = openSearchTopic(title: 'Alpha topic', body: 'alpha cat post', extra: ['category' => 'alpha-cat']);
    [, $inBeta] = openSearchTopic(title: 'Beta topic', body: 'beta cat post', extra: ['category' => 'beta-cat']);

    $ids = fsearchResultIds(fsearchRun(['category' => 'alpha-cat'])->assertOk());

    expect($ids)->toContain($inAlpha)
        ->and($ids)->not->toContain($inBeta);
});

it('returns an empty page for an unknown ?category slug (no-match sentinel, not ignored)', function (): void {
    makeSearchCategory('real-cat');
    openSearchTopic(body: 'in a real category', extra: ['category' => 'real-cat']);

    $ids = fsearchResultIds(fsearchRun(['category' => 'ghost-cat'])->assertOk());

    expect($ids)->toBe([]);
});

it('narrows results by the ?tag facet via the topic-tags pivot', function (): void {
    makeSearchCategory('general');
    makeSearchTag('tagged');
    makeSearchTag('other');

    [, $tagged] = openSearchTopic(
        title: 'Tagged topic',
        body: 'has the tag',
        extra: ['category' => 'general', 'tags' => ['tagged']],
    );
    [, $untagged] = openSearchTopic(
        title: 'Untagged topic',
        body: 'no such tag',
        extra: ['category' => 'general', 'tags' => ['other']],
    );

    $ids = fsearchResultIds(fsearchRun(['tag' => 'tagged'])->assertOk());

    expect($ids)->toContain($tagged)
        ->and($ids)->not->toContain($untagged);
});

it('narrows results by the ?author facet', function (): void {
    [$channelId] = openSearchTopic(authorId: '3daf0f6a-f3bd-057e-fc64-086976cd20f7', body: 'post by A');
    seatSearchMember($channelId, '53a2ba3f-22c9-7daf-eabe-06ade4433251');
    $byB = searchReply($channelId, 'post by B', '53a2ba3f-22c9-7daf-eabe-06ade4433251');
    $byA = searchReply($channelId, 'second post by A', '3daf0f6a-f3bd-057e-fc64-086976cd20f7');

    $ids = fsearchResultIds(fsearchRun(['author' => '3daf0f6a-f3bd-057e-fc64-086976cd20f7'])->assertOk());

    expect($ids)->toContain($byA)
        ->and($ids)->not->toContain($byB);
});

it('composes the q term with a facet', function (): void {
    makeSearchCategory('compose-cat');
    makeSearchCategory('elsewhere-cat');

    // Same term, different categories: only the in-category match survives q + facet.
    [, $inCat] = openSearchTopic(title: 'In cat', body: 'gadget in cat', extra: ['category' => 'compose-cat']);
    [, $outCat] = openSearchTopic(title: 'Out cat', body: 'gadget elsewhere', extra: ['category' => 'elsewhere-cat']);

    $ids = fsearchResultIds(fsearchRun(['q' => 'gadget', 'category' => 'compose-cat'])->assertOk());

    expect($ids)->toContain($inCat)
        ->and($ids)->not->toContain($outCat);
});

// ===========================================================================
// AC4 — SOLVED facet + accepted badge (query-time topic join, no staleness)
// ===========================================================================

it('includes a solved post and excludes an unsolved one when ?solved=1', function (): void {
    // "solved" = the topic has an accepted answer. The facet is a query-time LEFT JOIN to
    // forum_topics.accepted_message_id, so a plain accept (no re-projection) is enough.
    [$channelId, $firstMessageId, $slug] = openSearchTopic(body: 'question awaiting answer');
    $answer = searchReply($channelId, 'the accepted answer body', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    acceptSearchAnswer($slug, $answer, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    $solvedIds = fsearchResultIds(fsearchRun(['solved' => 1])->assertOk());
    $unsolvedIds = fsearchResultIds(fsearchRun(['solved' => 0])->assertOk());

    // Both posts belong to a now-solved topic, so both appear under ?solved=1 (the topic
    // has an accepted answer) and neither appears under ?solved=0.
    expect($solvedIds)->toContain($answer, $firstMessageId)
        ->and($unsolvedIds)->not->toContain($answer)
        ->and($unsolvedIds)->not->toContain($firstMessageId);
});

it('does not call a topic solved while its accepted answer is hidden from the viewer', function (): void {
    $owner = '25f2b827-1f7f-fa7e-5a33-96421f54155f';
    [$channelId, $firstMessageId, $slug] = openSearchTopic(body: 'question with a hidden answer');
    $answer = searchReply($channelId, 'the answer that gets hidden', $owner);
    acceptSearchAnswer($slug, $answer, $owner)->assertOk();
    hideSearchPost($answer, $owner)->assertOk();

    // Solved follows the exact viewer's visibility: members see an unsolved topic, moderators see its answer.
    expect(fsearchResultIds(fsearchRun(['solved' => 1])->assertOk()))->not->toContain($firstMessageId)
        ->and(fsearchResultIds(fsearchRun(['solved' => 0])->assertOk()))->toContain($firstMessageId)
        ->and(fsearchResultIds(fsearchRun(['solved' => 1], $owner)->assertOk()))->toContain($firstMessageId)
        ->and(fsearchResultIds(fsearchRun(['solved' => 0], $owner)->assertOk()))->not->toContain($firstMessageId);
});

it('excludes an unsolved topic from ?solved=1 and includes it in ?solved=0', function (): void {
    // A topic with no accepted answer: its posts are absent from ?solved=1 and present in
    // ?solved=0 (the topic join yields a NULL accepted_message_id).
    [, $firstMessageId] = openSearchTopic(body: 'still-open question');

    $solvedIds = fsearchResultIds(fsearchRun(['solved' => 1])->assertOk());
    $unsolvedIds = fsearchResultIds(fsearchRun(['solved' => 0])->assertOk());

    expect($solvedIds)->not->toContain($firstMessageId)
        ->and($unsolvedIds)->toContain($firstMessageId);
});

it('returns a topic solved AFTER projection under ?solved=1 with NO re-projection (query-time topic join)', function (): void {
    // Post -> project. Accept AFTER projection stamps only the topic pointer and does NOT
    // re-drive the projection listener. Because ?solved reads the topic's accepted pointer
    // via a query-time LEFT JOIN (not a stale denormalised column), the genuinely-solved
    // answer IS returned — the staleness defect is fixed.
    [$channelId, , $slug] = openSearchTopic(body: 'stale solved question');
    $answer = searchReply($channelId, 'answer accepted after projection', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    // Right after posting the topic has no accepted answer -> not solved.
    expect(fsearchResultIds(fsearchRun(['solved' => 1])->assertOk()))->not->toContain($answer);

    acceptSearchAnswer($slug, $answer, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    // The pointer is set on the topic (no search re-projection happened)...
    $topicAccepted = ForumTopic::query()
        ->where('channel_id', $channelId)
        ->value('accepted_message_id');
    expect((string) $topicAccepted)->toBe($answer);

    // ...and ?solved=1 now returns the answer WITHOUT any re-projection (the fix).
    $solvedIds = fsearchResultIds(fsearchRun(['solved' => 1])->assertOk());
    expect($solvedIds)->toContain($answer);
});

it('computes the accepted badge from the CURRENT accepted answer and flips it when the accepted answer switches', function (): void {
    // The is_accepted badge is a query-time comparison to forum_topics.accepted_message_id,
    // so it reflects the current accepted answer with no re-projection and flips when the
    // accepted answer is switched to another post.
    [$channelId, , $slug] = openSearchTopic(body: 'question with two candidate answers');
    $first = searchReply($channelId, 'first candidate answer', '25f2b827-1f7f-fa7e-5a33-96421f54155f');
    $second = searchReply($channelId, 'second candidate answer', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    acceptSearchAnswer($slug, $first, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    $badges = badgesByMessageId(fsearchRun()->assertOk());
    expect($badges[$first])->toBeTrue()
        ->and($badges[$second])->toBeFalse();

    // Switch the accepted answer to the second post — the badge follows, no re-projection.
    acceptSearchAnswer($slug, $second, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    $badges = badgesByMessageId(fsearchRun()->assertOk());
    expect($badges[$first])->toBeFalse()
        ->and($badges[$second])->toBeTrue();
});

// ===========================================================================
// AC5 — VISIBILITY (hidden posts excluded from a normal viewer)
// ===========================================================================

it('returns no hit from a topic the searcher may not view, and stops once its seat is gone', function (): void {
    [$channelId, $firstId] = openSearchTopic(body: 'the seat-bound needle');
    $outsider = '5a5b5c5d-1e2f-4a3b-8c4d-5e6f7a8b9c0d';

    expect(fsearchResultIds(fsearchRun(['q' => 'needle'])->assertOk()))->toContain($firstId)
        ->and(fsearchResultIds(fsearchRun(['q' => 'needle'], $outsider)->assertOk()))->toBe([])
        ->and(fsearchResultIds(fsearchRun([], $outsider)->assertOk()))->toBe([]);

    ForumMember::query()->where('channel_id', $channelId)->where('actor_id', FSEARCH_READER)->update(['left_at' => now()]);

    expect(fsearchResultIds(fsearchRun(['q' => 'needle'])->assertOk()))->toBe([]);
});

it('excludes a moderator-hidden post from search results for a normal viewer', function (): void {
    [$channelId] = openSearchTopic(body: 'visible parent post');
    $visible = searchReply($channelId, 'kryptonite visible reply', '25f2b827-1f7f-fa7e-5a33-96421f54155f');
    $hidden = searchReply($channelId, 'kryptonite hidden reply', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    // owner-1 is seated as Owner -> holds DeleteAnyMessage -> can hide.
    hideSearchPost($hidden, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    $ids = fsearchResultIds(fsearchRun(['q' => 'kryptonite'])->assertOk());

    expect($ids)->toContain($visible)
        ->and($ids)->not->toContain($hidden);
});

// ===========================================================================
// AC6 — CURSOR (recent sort stable across pages)
// ===========================================================================

it('cursor-paginates the default recent sort stably across pages (newest-first, no skip/dup)', function (): void {
    [$channelId, $firstMessageId] = openSearchTopic(body: 'cursor seed post');

    // >=3 matching docs total (first post + three replies) with distinct, increasing
    // created_at (each reply advances the clock), so the (created_at DESC, message_id
    // DESC) cursor key is well-ordered.
    $r1 = searchReply($channelId, 'cursor reply one', '25f2b827-1f7f-fa7e-5a33-96421f54155f');
    $r2 = searchReply($channelId, 'cursor reply two', '25f2b827-1f7f-fa7e-5a33-96421f54155f');
    $r3 = searchReply($channelId, 'cursor reply three', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    $expectedCount = 4;

    // Page 1 (limit 2).
    $page1 = fsearchRun(['q' => 'cursor', 'limit' => 2])->assertOk();
    $page1Ids = fsearchResultIds($page1);
    expect($page1Ids)->toHaveCount(2);

    $next = $page1->json('meta.next_cursor');
    expect($next)->not->toBeNull();

    // Page 2 (same limit, following the cursor).
    $page2 = fsearchRun(['q' => 'cursor', 'limit' => 2, 'cursor' => $next])->assertOk();
    $page2Ids = fsearchResultIds($page2);

    $seen = array_merge($page1Ids, $page2Ids);

    // No dup, no skip: every matching doc appears exactly once across the two pages.
    expect($seen)->toHaveCount($expectedCount)
        ->and(array_unique($seen))->toHaveCount($expectedCount)
        ->and($seen)->toContain($firstMessageId, $r1, $r2, $r3);

    // Newest-first: the most recent reply leads page 1.
    expect($page1Ids[0])->toBe($r3);
});

it('serves relevance by rank on PostgreSQL and by recent cursor pages on other drivers', function (): void {
    [$channelId, $best] = openSearchTopic(body: str_repeat('rankproof ', 12));
    $middle = searchReply($channelId, 'rankproof middle', '25f2b827-1f7f-fa7e-5a33-96421f54155f');
    $newest = searchReply($channelId, 'rankproof newest', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    $page = fsearchRun(['q' => 'rankproof', 'sort' => 'relevance', 'limit' => 1])->assertOk();

    if ((new ForumSearchDocument)->getConnection()->getDriverName() === 'pgsql') {
        expect(fsearchResultIds($page))->toBe([$best])
            ->and($page->json())->not->toHaveKey('meta.next_cursor');

        $two = fsearchRun(['q' => 'rankproof', 'sort' => 'relevance', 'limit' => 2])->assertOk();
        $all = fsearchRun(['q' => 'rankproof', 'sort' => 'relevance', 'limit' => 3])->assertOk();
        expect(fsearchResultIds($two))->toBe([$best, $newest])
            ->and(fsearchResultIds($all))->toBe([$best, $newest, $middle])
            ->and($two->json())->not->toHaveKey('meta.next_cursor');

        $recent = fsearchRun(['q' => 'rankproof', 'sort' => 'recent', 'limit' => 1])->assertOk();
        $cursor = $recent->json('meta.next_cursor');
        expect($cursor)->toBeString();
        fsearchRun(['q' => 'rankproof', 'sort' => 'relevance', 'limit' => 1, 'cursor' => $cursor])
            ->assertUnprocessable();
        $scope = json_decode(explode('.', base64_decode(strtr($cursor, '-_', '+/'), true), 2)[1], true, flags: JSON_THROW_ON_ERROR);
        $relevanceScope = str_replace('"sort":"recent"', '"sort":"relevance"', $scope['s']);
        $relevanceCursor = HistoryCursor::wrap($relevanceScope, $scope['c']);
        fsearchRun(['q' => 'rankproof', 'sort' => 'relevance', 'limit' => 1, 'cursor' => $relevanceCursor])
            ->assertUnprocessable()->assertJsonPath('errors.0.pointer', '#/cursor')->assertJsonPath('errors.0.detail', 'invalid_cursor');

        return;
    }

    $recent = fsearchRun(['q' => 'rankproof', 'sort' => 'recent', 'limit' => 1])->assertOk();
    expect(fsearchResultIds($page))->toBe([$newest])
        ->and(fsearchResultIds($page))->toBe(fsearchResultIds($recent));
    $cursor = $page->json('meta.next_cursor');
    expect($cursor)->not->toBeNull();
    $next = fsearchRun(['q' => 'rankproof', 'sort' => 'relevance', 'limit' => 1, 'cursor' => $cursor])->assertOk();
    expect(fsearchResultIds($next))->toBe([$middle]);
});
