<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\Internal\Models\ForumChannel;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Ranking\Internal\Enums\ForumFeedSort;
use Chatom\Forum\Ranking\Internal\Persistence\ForumRankingReadRepository;
use Chatom\Forum\Ranking\Internal\Services\ForumRankKey;
use Chatom\Forum\Ranking\Internal\Services\HotScore;
use Chatom\Forum\Taxonomy\Internal\Models\ForumCategory;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTag;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Votes\Internal\Models\ForumMessageVote;
use Chatom\Members\Enums\MemberRole;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * Slice forum-4 (topic feed ranking) — the HotScore FORMULA (unit), the DIRTY-FLAG
 * hot path (vote/new-post flip needs_rerank WITHOUT inline recompute), the
 * chatom:forum:rerank COMMAND (the ranking source of truth, idempotent), the
 * CURSOR-SAFE ?sort=hot|top|new|latest feed order (stable pagination — the failure
 * mode that broke the old ?sort=best) and its COMPOSITION with the category/tag
 * filters plus the unchanged default when ?sort is absent/unknown.
 *
 * Actor wiring mirrors ForumVoteTest / ForumAcceptAnswerTest: a header-driven
 * ActorProvider bound via config('chatom.user.resolver') resolves the acting Actor
 * from X-Chatom-Actor. openRankedTopic() seats its author as Owner; extra voters are
 * seated as Members so the forum vote gate admits them.
 */
uses(RefreshDatabase::class);

// ---------------------------------------------------------------------------
// Test actor wiring — a header-driven ActorProvider bound via config
// ---------------------------------------------------------------------------

function rankActor(string|int $id): Actor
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

            return $id === null || $id === '' ? null : rankActor($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return rankActor($id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);

    // Keep the side-effect pipes silent on Null transports.
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

afterEach(function (): void {
    // Several helpers advance the clock (created_at / slow-mode floor); reset it so a
    // fixed test time never leaks into the next test.
    Carbon::setTestNow();
});

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/**
 * @return array<string, string>
 */
function rankHeaders(string|int $actorId): array
{
    return ['X-Chatom-Actor' => (string) $actorId];
}

function rankUrl(string $name, array $parameters = []): string
{
    return route('chatom.forum.'.$name, $parameters);
}

/**
 * Open a topic over HTTP and return [channelId, firstMessageId, slug].
 *
 * @return array{0: string, 1: string, 2: string}
 */
function openRankedTopic(string|int $authorId = '25f2b827-1f7f-fa7e-5a33-96421f54155f', string $title = 'Ranked Topic', array $extra = []): array
{
    $created = test()->postJson(
        rankUrl('topics.store'),
        array_merge(['title' => $title, 'body' => 'first post'], $extra),
        rankHeaders($authorId),
    )->assertCreated();

    return [
        (string) $created->json('data.channel_id'),
        (string) $created->json('data.first_message_id'),
        (string) $created->json('data.slug'),
    ];
}

/**
 * Seat an actor on a channel with the given role so the vote gate admits them.
 */
function seatRanker(string $channelId, string|int $actorId, MemberRole $role = MemberRole::Member): void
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
 * Cast a vote over HTTP.
 */
function rankVote(string $messageId, int $value, string|int $actorId): TestResponse
{
    return test()->postJson(
        rankUrl('messages.vote', ['id' => $messageId]),
        ['value' => $value],
        rankHeaders($actorId),
    );
}

/**
 * Post an extra reply into a forum channel (past the 5s slow-mode floor) and return
 * its message id.
 */
function rankReply(string $channelId, string $body, string|int $actorId): string
{
    Carbon::setTestNow(now()->addSeconds(10));

    $reply = test()->postJson(
        route('chatom.messages.store', ['channel' => $channelId]),
        ['body' => $body, 'space' => 'forum'],
        rankHeaders($actorId),
    )->assertCreated();

    return (string) $reply->json('data.id');
}

function makeRankCategory(string $slug): ForumCategory
{
    return ForumCategory::query()->create([
        'slug' => $slug,
        'title' => ucfirst($slug),
        'position' => 0,
    ]);
}

function makeRankTag(string $slug): ForumTag
{
    return ForumTag::query()->create([
        'slug' => $slug,
        'title' => ucfirst($slug),
        'type' => 'facet',
        'is_restricted' => false,
    ]);
}

/**
 * Directly set stored scores on a topic (bypassing the reranker) so a sort test has
 * a fully-determined order without depending on the formula's numeric output.
 */
function setScores(string $channelId, float $hot, float $top): void
{
    ForumTopic::query()->whereKey($channelId)->update([
        'hot_score' => $hot,
        'top_score' => $top,
        'hot_rank_key' => ForumRankKey::fromFloat($hot),
        'top_rank_key' => ForumRankKey::fromFloat($top),
        'needs_rerank' => false,
    ]);
}

it('counts every visible reply when the opening post is hidden', function (): void {
    $author = '25f2b827-1f7f-fa7e-5a33-96421f54155f';
    [$channel, $first] = openRankedTopic($author);
    rankReply($channel, 'reply', $author);
    ForumMessage::query()->whereKey($first)->update(['status' => 'hidden']);

    expect(app(ForumRankingReadRepository::class)->signalsFor([$channel])[$channel]->replyCount)->toBe(1);
});

// ===========================================================================
// AC1 — HotScore FORMULA (unit): pinned numeric cases + edge (quality 0/negative)
// ===========================================================================

it('computes quality as vote_score + 1.2*ln(1+replies) + accepted bonus', function (): void {
    $hot = new HotScore;

    // 10 + 1.2*ln(6) + 2 = 14.150111363074...
    expect($hot->quality(voteScore: 10, replyCount: 5, hasAcceptedAnswer: true))
        ->toBeGreaterThan(14.150111363074 - 1e-9)
        ->toBeLessThan(14.150111363074 + 1e-9);

    // 3 + 1.2*ln(3) + 0 = 4.3183347464017...
    expect($hot->quality(voteScore: 3, replyCount: 2, hasAcceptedAnswer: false))
        ->toBeGreaterThan(4.3183347464017 - 1e-9)
        ->toBeLessThan(4.3183347464017 + 1e-9);

    // No replies, no votes, no accepted answer -> exactly 0 quality.
    expect($hot->quality(voteScore: 0, replyCount: 0, hasAcceptedAnswer: false))->toBe(0.0);

    // A negative vote sum with no offsetting signal stays negative (sign preserved).
    expect($hot->quality(voteScore: -5, replyCount: 0, hasAcceptedAnswer: false))->toBe(-5.0);
});

it('computes hot as sign(quality)*log10(max(|quality|,1)) + age term', function (): void {
    $hot = new HotScore;

    // Reddit epoch: at created_at == EPOCH the age term is 0, and quality 14.15 gives
    // sign(+)*log10(14.150111363074) + 0 = 1.1507598578...
    $atEpoch = Carbon::createFromTimestampUTC(HotScore::EPOCH);
    expect($hot->hot(quality: 14.150111363074, createdAt: $atEpoch))
        ->toBeGreaterThan(1.1507598578 - 1e-6)
        ->toBeLessThan(1.1507598578 + 1e-6);

    // Full case A: quality 14.150111363074 at ts 1234567890 = 2235.3704709689...
    expect($hot->hot(quality: 14.150111363074, createdAt: Carbon::createFromTimestampUTC(1234567890)))
        ->toBeGreaterThan(2235.3704709689 - 1e-6)
        ->toBeLessThan(2235.3704709689 + 1e-6);
});

it('preserves a negative sign and floors the log at 1 for the hot score', function (): void {
    $hot = new HotScore;

    // quality 0 -> sign 0 -> the log term vanishes; hot is purely the age term.
    // At EPOCH that is exactly 0.
    expect($hot->hot(quality: 0.0, createdAt: Carbon::createFromTimestampUTC(HotScore::EPOCH)))
        ->toBe(0.0);

    // Negative quality: sign(-1)*log10(max(5,1)) + age term. At ts 1234567890 the age
    // term is (1234567890-EPOCH)/45000 = 2234.220841..., minus log10(5)=0.69897 gives
    // 2233.5207411068... — the sign flips the log term DOWN, never the age term.
    expect($hot->hot(quality: -5.0, createdAt: Carbon::createFromTimestampUTC(1234567890)))
        ->toBeGreaterThan(2233.5207411068 - 1e-6)
        ->toBeLessThan(2233.5207411068 + 1e-6);

    // |quality| < 1 is floored at 1 so log10 never goes negative: sign(+)*log10(1)=0.
    expect($hot->hot(quality: 0.4, createdAt: Carbon::createFromTimestampUTC(HotScore::EPOCH)))
        ->toBe(0.0);
});

// ===========================================================================
// AC2 — DIRTY-FLAG without inline recompute
// ===========================================================================

it('flips needs_rerank on a vote WITHOUT recomputing hot_score inline', function (): void {
    [$channelId, $firstMessageId] = openRankedTopic();

    // Start from a clean, scored baseline so we can prove the vote does NOT touch it.
    setScores($channelId, hot: 42.0, top: 7.0);
    $before = ForumTopic::query()->findOrFail($channelId);
    expect($before->needs_rerank)->toBeFalse()
        ->and($before->hot_score)->toBe(42.0)
        ->and($before->top_score)->toBe(7.0);

    rankVote($firstMessageId, ForumMessageVote::UP, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    $after = ForumTopic::query()->findOrFail($channelId);

    // The vote marked the topic dirty but the scores are UNCHANGED — the compute is the
    // reranker's job, never the request path.
    expect($after->needs_rerank)->toBeTrue()
        ->and($after->hot_score)->toBe(42.0)
        ->and($after->top_score)->toBe(7.0);
});

it('marks the topic dirty when a new reply lands via the MessageSent listener', function (): void {
    [$channelId] = openRankedTopic();

    setScores($channelId, hot: 5.0, top: 5.0);
    expect(ForumTopic::query()->findOrFail($channelId)->needs_rerank)->toBeFalse();

    // A new post (reply) in the topic is ranking signal — the listener flips the flag
    // WITHOUT writing a score column.
    rankReply($channelId, 'a reply', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    $after = ForumTopic::query()->findOrFail($channelId);
    expect($after->needs_rerank)->toBeTrue()
        ->and($after->hot_score)->toBe(5.0)
        ->and($after->top_score)->toBe(5.0);
});

// ===========================================================================
// AC3 — chatom:forum:rerank COMMAND: recompute, idempotent, non-dirty untouched
// ===========================================================================

it('recomputes dirty topics, clears the flag and stamps score_updated_at', function (): void {
    [$channelId, $firstMessageId] = openRankedTopic();

    // Give the topic real signal: one reply + one up-vote, then confirm it is dirty
    // (vote/reply both flip the flag) but not yet scored.
    rankReply($channelId, 'reply raising signal', '25f2b827-1f7f-fa7e-5a33-96421f54155f');
    rankVote($firstMessageId, ForumMessageVote::UP, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    // Force a known pre-rerank baseline so the reranker's write is observable.
    ForumTopic::query()->whereKey($channelId)->update([
        'hot_score' => 0.0,
        'top_score' => 0.0,
        'score_updated_at' => null,
        'needs_rerank' => true,
    ]);

    $topic = ForumTopic::query()->findOrFail($channelId);
    $replyCount = 1;                 // one reply beyond the OP
    $voteScore = 1;                  // one up-vote
    $expectedTop = (new HotScore)->quality(
        voteScore: $voteScore,
        replyCount: $replyCount,
        hasAcceptedAnswer: false,
    );
    $expectedHot = (new HotScore)->hot(quality: $expectedTop, createdAt: $topic->created_at);

    $this->artisan('chatom:forum:rerank')->assertExitCode(0);

    $reranked = ForumTopic::query()->findOrFail($channelId);

    expect($reranked->needs_rerank)->toBeFalse()
        ->and($reranked->score_updated_at)->not->toBeNull()
        ->and($reranked->top_score)->toBeGreaterThan($expectedTop - 1e-6)
        ->and($reranked->top_score)->toBeLessThan($expectedTop + 1e-6)
        ->and($reranked->hot_score)->toBeGreaterThan($expectedHot - 1e-6)
        ->and($reranked->hot_score)->toBeLessThan($expectedHot + 1e-6);
});

it('is idempotent: a second immediate rerank changes nothing new', function (): void {
    [$channelId, $firstMessageId] = openRankedTopic();

    rankVote($firstMessageId, ForumMessageVote::UP, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    $this->artisan('chatom:forum:rerank')->assertExitCode(0);

    $first = ForumTopic::query()->findOrFail($channelId);

    // A fixed signal produces the same scores; the second run re-clears an already-clear
    // flag and writes identical hot/top.
    $this->artisan('chatom:forum:rerank')->assertExitCode(0);

    $second = ForumTopic::query()->findOrFail($channelId);

    expect($second->hot_score)->toBe($first->hot_score)
        ->and($second->top_score)->toBe($first->top_score)
        ->and($second->needs_rerank)->toBeFalse();
});

it('leaves a non-dirty, already-scored topic untouched', function (): void {
    [$channelId] = openRankedTopic();

    // Score it manually and clear the flag; its activity is behind its scoring, so the
    // reranker's activity safety-net must NOT pick it up either.
    Carbon::setTestNow(now()->addMinutes(5));
    ForumTopic::query()->whereKey($channelId)->update([
        'hot_score' => 123.456,
        'top_score' => 78.9,
        'score_updated_at' => now(),
        'needs_rerank' => false,
    ]);
    Carbon::setTestNow();

    $this->artisan('chatom:forum:rerank')->assertExitCode(0);

    $after = ForumTopic::query()->findOrFail($channelId);

    // Untouched — the hand-set (non-formula) scores survive because the topic was
    // neither flagged nor activity-changed.
    expect($after->hot_score)->toBe(123.456)
        ->and($after->top_score)->toBe(78.9)
        ->and($after->needs_rerank)->toBeFalse();
});

it('reranks changed activity with needs_rerank false and then leaves the scored topic untouched', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-01-01 10:00:00', 'UTC'));
    [$channelId, $firstMessageId] = openRankedTopic();

    $this->artisan('chatom:forum:rerank', ['--chunk' => 1])
        ->expectsOutputToContain('Reranked 1 forum topic(s).')
        ->assertExitCode(0);
    $before = ForumTopic::query()->findOrFail($channelId);

    rankReply($channelId, 'activity after scoring', '25f2b827-1f7f-fa7e-5a33-96421f54155f');
    rankVote($firstMessageId, ForumMessageVote::UP, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();
    // Simulate a missed dirty flag while preserving the previous, non-null scoring timestamp.
    ForumTopic::query()->whereKey($channelId)->update(['needs_rerank' => false]);

    $stale = ForumTopic::query()->findOrFail($channelId);
    $channel = ForumChannel::query()->findOrFail($channelId);
    expect($stale->needs_rerank)->toBeFalse()
        ->and($stale->score_updated_at)->not->toBeNull()
        ->and($stale->score_updated_at->equalTo($before->score_updated_at))->toBeTrue()
        ->and($channel->last_message_at->greaterThan($stale->score_updated_at))->toBeTrue()
        ->and($stale->hot_score)->toBe($before->hot_score)
        ->and($stale->top_score)->toBe($before->top_score);

    Carbon::setTestNow(now()->addMinute());
    $scoredAt = now();
    $expectedTop = (new HotScore)->quality(voteScore: 1, replyCount: 1, hasAcceptedAnswer: false);
    $expectedHot = (new HotScore)->hot(quality: $expectedTop, createdAt: $stale->created_at);

    $this->artisan('chatom:forum:rerank', ['--chunk' => 1])
        ->expectsOutputToContain('Reranked 1 forum topic(s).')
        ->assertExitCode(0);

    $reranked = ForumTopic::query()->findOrFail($channelId);
    expect($reranked->needs_rerank)->toBeFalse()
        ->and($reranked->score_updated_at->equalTo($scoredAt))->toBeTrue()
        ->and($reranked->score_updated_at->greaterThan($channel->last_message_at))->toBeTrue()
        ->and($reranked->hot_score)->not->toBe($before->hot_score)
        ->and($reranked->top_score)->not->toBe($before->top_score)
        ->and($reranked->hot_score)->toEqualWithDelta($expectedHot, 1e-6)
        ->and($reranked->top_score)->toEqualWithDelta($expectedTop, 1e-6)
        ->and($reranked->hot_rank_key)->toBe(ForumRankKey::fromFloat($expectedHot))
        ->and($reranked->top_rank_key)->toBe(ForumRankKey::fromFloat($expectedTop));

    $remaining = $reranked->getConnection()->transaction(
        static fn (): Collection => app(ForumRankingReadRepository::class)->lockDirtyChunk(limit: 1),
    );
    expect($remaining)->toBeEmpty();

    Carbon::setTestNow(now()->addMinute());
    $this->artisan('chatom:forum:rerank', ['--chunk' => 1])
        ->expectsOutputToContain('Reranked 0 forum topic(s).')
        ->assertExitCode(0);

    expect(ForumTopic::query()->findOrFail($channelId)->getRawOriginal())->toBe($reranked->getRawOriginal());
});

// ===========================================================================
/**
 * The Laravel seek token carried inside the signed, scope-bound history cursor
 * that clients echo back.
 */
function signedCursorSeekToken(string $signed): string
{
    $decoded = (string) base64_decode(strtr($signed, '-_', '+/'), true);
    $payload = json_decode(explode('.', $decoded, 2)[1], true, flags: JSON_THROW_ON_ERROR);

    return (string) $payload['c'];
}

// AC4 — CURSOR-SAFE SORT: ?sort=hot|top|new pages stably (no skip/duplicate)
// ===========================================================================

/**
 * Open N topics with fully-determined stored scores and return their slugs in the
 * expected sort order (score DESC). Scores are hand-set so the order is deterministic
 * regardless of created_at.
 *
 * @return array{0: array<int, string>, 1: array<int, string>} [slugsByExpectedOrder, channelIds]
 */
function seedScoredTopics(): array
{
    $spec = [
        ['title' => 'Alpha', 'hot' => 30.0, 'top' => 5.0],
        ['title' => 'Bravo', 'hot' => 20.0, 'top' => 15.0],
        ['title' => 'Charlie', 'hot' => 10.0, 'top' => 25.0],
    ];

    $rows = [];

    foreach ($spec as $t) {
        [$channelId, , $slug] = openRankedTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', $t['title']);
        setScores($channelId, hot: $t['hot'], top: $t['top']);
        $rows[$slug] = ['hot' => $t['hot'], 'top' => $t['top'], 'channel' => $channelId];
    }

    return [$rows, array_column($rows, 'channel')];
}

/**
 * Walk every page of the sorted feed with the given limit, returning the flat slug
 * sequence across all pages.
 *
 * @return array<int, string>
 */
function pageAllSlugs(string $sort, int $limit): array
{
    $slugs = [];
    $cursor = null;

    do {
        $url = rankUrl('topics.index')."?sort={$sort}&limit={$limit}";

        if ($cursor !== null) {
            $url .= '&cursor='.$cursor;
        }

        $page = test()->getJson($url, rankHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))->assertOk();

        foreach ($page->json('data') as $row) {
            $slugs[] = $row['slug'];
        }

        $cursor = $page->json('meta.next_cursor');
    } while ($cursor !== null);

    return $slugs;
}

it('orders ?sort=hot by hot_score desc and cursor-paginates stably (limit=1)', function (): void {
    [$rows] = seedScoredTopics();

    // Expected: Alpha(30) > Bravo(20) > Charlie(10).
    $expected = ['alpha', 'bravo', 'charlie'];

    // Single-shot (large page) confirms the order.
    $single = collect(
        test()->getJson(rankUrl('topics.index').'?sort=hot&limit=20', rankHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))
            ->assertOk()->json('data'),
    )->pluck('slug')->all();
    expect($single)->toBe($expected);

    $firstPage = test()->getJson(rankUrl('topics.index').'?sort=hot&limit=1', rankHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))
        ->assertOk();
    $boundary = $firstPage->json('data.0.hot_rank_key');
    $cursor = Cursor::fromEncoded(signedCursorSeekToken((string) $firstPage->json('meta.next_cursor')));
    $rankParameters = array_filter(
        $cursor->toArray(),
        static fn (mixed $value, string $key): bool => str_ends_with($key, 'hot_rank_key'),
        ARRAY_FILTER_USE_BOTH,
    );
    expect($firstPage->json('data.0.ranking_mode'))->toBe('live')
        ->and(array_values($rankParameters))->toBe([$boundary])
        ->and($boundary)->toBe(ForumRankKey::fromFloat(30.0));

    // Cursor pagination with limit=1 across 3 pages: every topic exactly once, no
    // skip, no duplicate — the failure mode that broke the old ?sort=best.
    $paged = pageAllSlugs('hot', limit: 1);
    expect($paged)->toBe($expected)
        ->and(array_unique($paged))->toHaveCount(3);
});

it('orders ?sort=top by top_score desc and cursor-paginates stably (limit=2)', function (): void {
    seedScoredTopics();

    // Expected: Charlie(25) > Bravo(15) > Alpha(5).
    $expected = ['charlie', 'bravo', 'alpha'];

    $single = collect(
        test()->getJson(rankUrl('topics.index').'?sort=top&limit=20', rankHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))
            ->assertOk()->json('data'),
    )->pluck('slug')->all();
    expect($single)->toBe($expected);

    // limit=2 => two pages [2,1]; reconstruct exactly once.
    $paged = pageAllSlugs('top', limit: 2);
    expect($paged)->toBe($expected)
        ->and(array_unique($paged))->toHaveCount(3);
});

it('orders ?sort=new by created_at desc and cursor-paginates stably', function (): void {
    // Distinct created_at so newest-first is fully determined.
    Carbon::setTestNow(Carbon::parse('2026-01-01 10:00:00'));
    [, , $oldSlug] = openRankedTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', 'Oldest');

    Carbon::setTestNow(Carbon::parse('2026-01-02 10:00:00'));
    [, , $midSlug] = openRankedTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', 'Middle');

    Carbon::setTestNow(Carbon::parse('2026-01-03 10:00:00'));
    [, , $newSlug] = openRankedTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', 'Newest');
    Carbon::setTestNow();

    $expected = [$newSlug, $midSlug, $oldSlug];

    $paged = pageAllSlugs('new', limit: 1);
    expect($paged)->toBe($expected)
        ->and(array_unique($paged))->toHaveCount(3);
});

it('orders ?sort=latest by recent activity (updated_at desc)', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-01-01 10:00:00'));
    [$chA, , $slugA] = openRankedTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', 'Topic A');

    Carbon::setTestNow(Carbon::parse('2026-01-02 10:00:00'));
    [, , $slugB] = openRankedTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', 'Topic B');

    Carbon::setTestNow(Carbon::parse('2026-01-03 10:00:00'));
    [, , $slugC] = openRankedTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', 'Topic C');

    // Now bump the OLDEST topic's activity: a reply flips needs_rerank and TOUCHES the
    // topic row (updated_at moves), so A jumps to the front of the latest feed.
    Carbon::setTestNow(Carbon::parse('2026-01-04 10:00:00'));
    rankReply($chA, 'fresh activity on A', '25f2b827-1f7f-fa7e-5a33-96421f54155f');
    Carbon::setTestNow();

    $slugs = collect(
        test()->getJson(rankUrl('topics.index').'?sort=latest&limit=20', rankHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))
            ->assertOk()->json('data'),
    )->pluck('slug')->all();

    // A (just active) leads; the rest fall back to their creation recency.
    expect($slugs)->toBe([$slugA, $slugC, $slugB]);
});

// ===========================================================================
// AC5 — COMPOSE with filters + DEFAULT/unknown sort keeps the current order
// ===========================================================================

it('composes ?sort=hot with the ?category= filter', function (): void {
    makeRankCategory('alpha');
    makeRankCategory('beta');

    [$ch1, , $s1] = openRankedTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', 'Alpha High', ['category' => 'alpha']);
    [$ch2, , $s2] = openRankedTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', 'Alpha Low', ['category' => 'alpha']);
    [$ch3, , $s3] = openRankedTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', 'Beta High', ['category' => 'beta']);

    setScores($ch1, hot: 50.0, top: 1.0);
    setScores($ch2, hot: 5.0, top: 1.0);
    setScores($ch3, hot: 99.0, top: 1.0); // highest hot, but in the OTHER category

    $slugs = collect(
        test()->getJson(rankUrl('topics.index').'?sort=hot&category=alpha&limit=20', rankHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))
            ->assertOk()->json('data'),
    )->pluck('slug')->all();

    // Only the alpha topics appear, ordered by hot_score desc — the higher-hot beta
    // topic is filtered out, proving sort composes with (does not override) the filter.
    expect($slugs)->toBe([$s1, $s2])
        ->and($slugs)->not->toContain($s3);
});

it('composes ?sort=hot with the ?tag= filter', function (): void {
    makeRankCategory('general');
    makeRankTag('hot-tag');

    [$ch1, , $s1] = openRankedTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', 'Tagged Low', ['category' => 'general', 'tags' => ['hot-tag']]);
    [$ch2, , $s2] = openRankedTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', 'Tagged High', ['category' => 'general', 'tags' => ['hot-tag']]);
    [$ch3, , $s3] = openRankedTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', 'Untagged High', ['category' => 'general']);

    setScores($ch1, hot: 10.0, top: 1.0);
    setScores($ch2, hot: 80.0, top: 1.0);
    setScores($ch3, hot: 90.0, top: 1.0); // highest, but untagged

    $slugs = collect(
        test()->getJson(rankUrl('topics.index').'?sort=hot&tag=hot-tag&limit=20', rankHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))
            ->assertOk()->json('data'),
    )->pluck('slug')->all();

    expect($slugs)->toBe([$s2, $s1])
        ->and($slugs)->not->toContain($s3);
});

it('keeps the default (newest-first) order when ?sort is absent', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-01-01 10:00:00'));
    [$chOld, , $old] = openRankedTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', 'Older');

    Carbon::setTestNow(Carbon::parse('2026-01-02 10:00:00'));
    [, , $new] = openRankedTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', 'Newer');
    Carbon::setTestNow();

    // Give the OLDER topic a huge hot_score — with no ?sort it must be IGNORED (default
    // is created_at desc), proving the ranking columns do not silently reorder the feed.
    setScores($chOld, hot: 999.0, top: 999.0);

    $slugs = collect(
        test()->getJson(rankUrl('topics.index').'?limit=20', rankHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))
            ->assertOk()->json('data'),
    )->pluck('slug')->all();

    expect($slugs)->toBe([$new, $old]);
});

it('falls back to the default order for an unknown ?sort value', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-01-01 10:00:00'));
    [$chOld, , $old] = openRankedTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', 'Older');

    Carbon::setTestNow(Carbon::parse('2026-01-02 10:00:00'));
    [, , $new] = openRankedTopic('25f2b827-1f7f-fa7e-5a33-96421f54155f', 'Newer');
    Carbon::setTestNow();

    setScores($chOld, hot: 999.0, top: 999.0);

    // An unknown ?sort must NOT error and must NOT reorder — it maps to null and keeps
    // the unchanged default (created_at desc).
    expect(ForumFeedSort::fromRequest('best'))->toBeNull();

    $slugs = collect(
        test()->getJson(rankUrl('topics.index').'?sort=best&limit=20', rankHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))
            ->assertOk()->json('data'),
    )->pluck('slug')->all();

    expect($slugs)->toBe([$new, $old]);
});

// ---------------------------------------------------------------------------
// Withheld posts do not score (review r5 #1, #3)
// ---------------------------------------------------------------------------

function rankedHide(string $messageId, string $action = 'hide'): void
{
    test()->postJson(
        rankUrl("messages.{$action}", ['id' => $messageId]),
        ['revision' => (int) (ForumMessage::query()->findOrFail($messageId)->revision ?? 1)],
        rankHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'),
    )->assertOk();
}

/** The top score as stored now, without a rerank. */
function rankedStoredTopScore(string $channelId): float
{
    return (float) ForumTopic::query()->findOrFail($channelId)->top_score;
}

function rankedTopScore(string $channelId): float
{
    test()->artisan('chatom:forum:rerank')->assertExitCode(0);

    return (float) ForumTopic::query()->findOrFail($channelId)->top_score;
}

it('counts no hidden, pending or deleted reply and none of their votes in the scores, rescored at once on hide, restore and delete (D18)', function (): void {
    [$channelId, $firstMessageId] = openRankedTopic();
    $visible = rankReply($channelId, 'visible reply', '25f2b827-1f7f-fa7e-5a33-96421f54155f');
    $voted = rankReply($channelId, 'reply with the votes', '25f2b827-1f7f-fa7e-5a33-96421f54155f');
    $pending = rankReply($channelId, 'pending reply', '25f2b827-1f7f-fa7e-5a33-96421f54155f');
    rankVote($voted, ForumMessageVote::UP, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    $hot = new HotScore;
    $before = rankedTopScore($channelId);

    expect($before)->toEqualWithDelta($hot->quality(voteScore: 1, replyCount: 3, hasAcceptedAnswer: false), 1e-6);

    rankedHide($voted);

    // Before any rerank: the stored score already leaves the hidden reply and its vote out.
    expect(ForumTopic::query()->findOrFail($channelId)->needs_rerank)->toBeFalse()
        ->and(rankedStoredTopScore($channelId))->toEqualWithDelta($hot->quality(voteScore: 0, replyCount: 2, hasAcceptedAnswer: false), 1e-6)
        ->and(rankedTopScore($channelId))->toEqualWithDelta($hot->quality(voteScore: 0, replyCount: 2, hasAcceptedAnswer: false), 1e-6);

    ForumMessage::query()->whereKey($pending)->update(['status' => MessageStatus::Pending->value]);
    ForumTopic::query()->whereKey($channelId)->update(['needs_rerank' => true]);

    expect(rankedTopScore($channelId))->toEqualWithDelta($hot->quality(voteScore: 0, replyCount: 1, hasAcceptedAnswer: false), 1e-6);

    rankedHide($voted, 'restore');

    expect(ForumTopic::query()->findOrFail($channelId)->needs_rerank)->toBeFalse()
        ->and(rankedStoredTopScore($channelId))->toEqualWithDelta($hot->quality(voteScore: 1, replyCount: 2, hasAcceptedAnswer: false), 1e-6)
        ->and(rankedTopScore($channelId))->toEqualWithDelta($hot->quality(voteScore: 1, replyCount: 2, hasAcceptedAnswer: false), 1e-6);

    test()->deleteJson(
        route('chatom.messages.destroy', ['message' => $visible]),
        ['revision' => (int) (ForumMessage::query()->findOrFail($visible)->revision ?? 1), 'space' => 'forum', 'scope' => 'everyone'],
        rankHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'),
    )->assertNoContent();

    expect(ForumTopic::query()->findOrFail($channelId)->needs_rerank)->toBeFalse()
        ->and(rankedStoredTopScore($channelId))->toEqualWithDelta($hot->quality(voteScore: 1, replyCount: 1, hasAcceptedAnswer: false), 1e-6)
        ->and(rankedTopScore($channelId))->toEqualWithDelta($hot->quality(voteScore: 1, replyCount: 1, hasAcceptedAnswer: false), 1e-6);

    expect($firstMessageId)->not->toBe('');
});

it('keeps a topic marked for rerank when the rescore after a delete fails (C9, D21)', function (): void {
    [$channelId] = openRankedTopic();
    $reply = rankReply($channelId, 'reply to delete', '25f2b827-1f7f-fa7e-5a33-96421f54155f');
    setScores($channelId, 1.0, 1.0);
    // The after-commit rescore is the only writer of hot_score: fail it, as a crash after the commit would.
    DB::beforeExecuting(static function (string $query): void {
        if (preg_match('/^\s*update\b.*\bhot_score\b/i', $query) === 1) {
            throw new RuntimeException('Rescore is down.');
        }
    });

    test()->deleteJson(
        route('chatom.messages.destroy', ['message' => $reply]),
        ['revision' => (int) (ForumMessage::query()->findOrFail($reply)->revision ?? 1), 'space' => 'forum', 'scope' => 'everyone'],
        rankHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'),
    )->assertNoContent();

    // Marked in the delete's own transaction (Project), so the failed rescore leaves the topic for the next rerank.
    expect(ForumMessage::query()->withTrashed()->findOrFail($reply)->trashed())->toBeTrue()
        ->and(ForumTopic::query()->findOrFail($channelId)->needs_rerank)->toBeTrue()
        ->and((float) ForumTopic::query()->findOrFail($channelId)->top_score)->toBe(1.0);
});

it('earns no accepted bonus while the accepted answer is withheld, and again after a restore', function (): void {
    [$channelId, , $slug] = openRankedTopic();
    $answer = rankReply($channelId, 'the answer', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    test()->postJson(rankUrl('topics.accept', ['slug' => $slug]), ['message_id' => $answer], rankHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))->assertOk();

    $hot = new HotScore;

    expect(rankedTopScore($channelId))->toEqualWithDelta($hot->quality(voteScore: 0, replyCount: 1, hasAcceptedAnswer: true), 1e-6);

    rankedHide($answer);

    expect(ForumTopic::query()->findOrFail($channelId)->accepted_message_id)->toBe($answer)
        ->and(rankedStoredTopScore($channelId))->toEqualWithDelta($hot->quality(voteScore: 0, replyCount: 0, hasAcceptedAnswer: false), 1e-6)
        ->and(rankedTopScore($channelId))->toEqualWithDelta($hot->quality(voteScore: 0, replyCount: 0, hasAcceptedAnswer: false), 1e-6);

    rankedHide($answer, 'restore');

    expect(rankedTopScore($channelId))->toEqualWithDelta($hot->quality(voteScore: 0, replyCount: 1, hasAcceptedAnswer: true), 1e-6);
});
