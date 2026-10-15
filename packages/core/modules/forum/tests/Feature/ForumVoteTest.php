<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Forum\Votes\Internal\Models\ForumMessageVote;
use Chatom\Forum\Votes\Internal\Models\ForumMessageVoteStat;
use Chatom\Forum\Votes\Internal\Services\WilsonScore;
use Chatom\Members\Enums\MemberRole;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

/**
 * Slice forum-3 (post votes) end-to-end against the real registered route
 * (POST /forum/messages/{id}/vote = chatom.forum.messages.vote) and the read path
 * (GET /forum/topics/{slug}) on SQLite + Null drivers.
 *
 * Drives the full vertical: CastVoteAction's race-safe single-ballot upsert/clear
 * keyed on the composite (message_id, member_id) PK, the in-transaction aggregate
 * recompute (counts + score + Wilson), the per-viewer projection the vote response
 * returns ({ myVote, score, up_count, down_count }), and the BATCHED, per-viewer
 * myVote merged under viewer_state.vote on the topic read page.
 *
 * Actor wiring mirrors ForumTopicCrudTest: a header-driven ActorProvider bound via
 * config('chatom.user.resolver') resolves the acting Actor from X-Chatom-Actor.
 * openTopic() seats its author as Owner; extra voters are seated as Members so the
 * forum vote gate (membership + InteractWithExtension grant) admits them.
 */
uses(RefreshDatabase::class);

// ---------------------------------------------------------------------------
// Test actor wiring — a header-driven ActorProvider bound via config
// ---------------------------------------------------------------------------

function voteActor(string|int $id): Actor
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

            return $id === null || $id === '' ? null : voteActor($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return voteActor($id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);

    // Keep the side-effect pipes silent on Null transports.
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/**
 * @return array<string, string>
 */
function voteHeaders(string|int $actorId): array
{
    return ['X-Chatom-Actor' => (string) $actorId];
}

function voteUrl(string $name, array $parameters = []): string
{
    return route('chatom.forum.'.$name, $parameters);
}

/**
 * Open a topic over HTTP and return [channelId, firstMessageId, slug].
 *
 * @return array{0: string, 1: string, 2: string}
 */
function openVotedTopic(string|int $authorId = '25f2b827-1f7f-fa7e-5a33-96421f54155f', string $title = 'Vote Topic'): array
{
    $created = test()->postJson(
        voteUrl('topics.store'),
        ['title' => $title, 'body' => 'first post'],
        voteHeaders($authorId),
    )->assertCreated();

    return [
        (string) $created->json('data.channel_id'),
        (string) $created->json('data.first_message_id'),
        (string) $created->json('data.slug'),
    ];
}

/**
 * Seat an actor on a channel with the given role so the vote gate (membership +
 * InteractWithExtension) and channel visibility admit them.
 */
function seatVoter(string $channelId, string|int $actorId, MemberRole $role = MemberRole::Member): void
{
    // Seat in the FORUM space roster (forum_members) — the topic channel lives on the
    // forum space, so the vote gate (membership + InteractWithExtension) reads here.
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
function castVote(string $messageId, int $value, string|int $actorId): TestResponse
{
    return test()->postJson(
        voteUrl('messages.vote', ['id' => $messageId]),
        ['value' => $value],
        voteHeaders($actorId),
    );
}

// ===========================================================================
// route registration
// ===========================================================================

it('registers the forum vote route under the chatom prefix', function (): void {
    expect(voteUrl('messages.vote', ['id' => 'abc']))->toContain('forum/messages/abc/vote');
});

// ===========================================================================
// AC1 — vote round-trip: value=1 records one up-vote, projection correct
// ===========================================================================

it('records one up-vote and returns the correct per-viewer projection', function (): void {
    [, $messageId] = openVotedTopic();

    $response = castVote($messageId, ForumMessageVote::UP, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    $response->assertJsonPath('vote.myVote', 1)
        ->assertJsonPath('vote.score', 1)
        ->assertJsonPath('vote.up_count', 1)
        ->assertJsonPath('vote.down_count', 0);

    // Exactly one ballot row exists, carrying the +1.
    expect(ForumMessageVote::query()->count())->toBe(1);

    $row = ForumMessageVote::query()->first();
    expect((string) $row->message_id)->toBe($messageId)
        ->and((string) $row->member_id)->toBe('25f2b827-1f7f-fa7e-5a33-96421f54155f')
        ->and($row->vote)->toBe(1);
});

// ===========================================================================
// AC2 — one-per-user + switch: +1 then -1 leaves ONE row and flips counters
// ===========================================================================

it('switches a vote from up to down keeping exactly one row and flipping counters', function (): void {
    [, $messageId] = openVotedTopic();

    castVote($messageId, ForumMessageVote::UP, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    expect(ForumMessageVote::query()->count())->toBe(1);

    $switched = castVote($messageId, ForumMessageVote::DOWN, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    // The same single row is updated (never a second insert), counters flip.
    expect(ForumMessageVote::query()->count())->toBe(1)
        ->and((int) ForumMessageVote::query()->value('vote'))->toBe(-1);

    $switched->assertJsonPath('vote.myVote', -1)
        ->assertJsonPath('vote.up_count', 0)
        ->assertJsonPath('vote.down_count', 1)
        ->assertJsonPath('vote.score', -1);

    // The aggregate stat row was recomputed in the same write.
    $stat = ForumMessageVoteStat::query()->findOrFail($messageId);
    expect($stat->up_count)->toBe(0)
        ->and($stat->down_count)->toBe(1)
        ->and($stat->score)->toBe(-1);
});

// ===========================================================================
// AC3 — desired ballot: re-sending the same value is unchanged; value=0 clears
// ===========================================================================

it('keeps a vote when the same desired value is re-sent', function (): void {
    [, $messageId] = openVotedTopic();

    castVote($messageId, ForumMessageVote::UP, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();
    ForumMessageVoteStat::query()->whereKey($messageId)->update(['needs_rerank' => false]);

    $repeated = castVote($messageId, ForumMessageVote::UP, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    expect(ForumMessageVote::query()->count())->toBe(1);
    expect(ForumMessageVoteStat::query()->findOrFail($messageId)->needs_rerank)->toBeFalse();

    $repeated->assertJsonPath('vote.myVote', 1)
        ->assertJsonPath('vote.up_count', 1)
        ->assertJsonPath('vote.down_count', 0)
        ->assertJsonPath('vote.score', 1);
});

it('clears a vote when value=0 is sent', function (): void {
    [, $messageId] = openVotedTopic();

    castVote($messageId, ForumMessageVote::DOWN, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();
    expect(ForumMessageVote::query()->count())->toBe(1);

    $cleared = castVote($messageId, ForumMessageVote::CLEAR, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    expect(ForumMessageVote::query()->count())->toBe(0);

    $cleared->assertJsonPath('vote.myVote', 0)
        ->assertJsonPath('vote.up_count', 0)
        ->assertJsonPath('vote.down_count', 0)
        ->assertJsonPath('vote.score', 0);
});

it('422s an out-of-range vote value', function (): void {
    [, $messageId] = openVotedTopic();

    castVote($messageId, 2, '25f2b827-1f7f-fa7e-5a33-96421f54155f')
        ->assertStatus(422)
        ->assertJsonFragment(['pointer' => '#/value']);

    expect(ForumMessageVote::query()->count())->toBe(0);
});

// ===========================================================================
// AC4 — Wilson is persisted = the service output; aggregate counts are correct
// ===========================================================================

it('persists wilson equal to the WilsonScore service output for the same counts', function (): void {
    [$channelId, $messageId] = openVotedTopic();

    // Seat nine extra members and have all ten vote up, one down — a 9/1 tally.
    foreach (range(1, 9) as $i) {
        $voter = fakeId("up-{$i}");
        seatVoter($channelId, $voter);
        castVote($messageId, ForumMessageVote::UP, $voter)->assertOk();
    }
    seatVoter($channelId, '05f7493b-c049-5da6-bea4-8b794214fffd');
    castVote($messageId, ForumMessageVote::DOWN, '05f7493b-c049-5da6-bea4-8b794214fffd')->assertOk();

    $stat = ForumMessageVoteStat::query()->findOrFail($messageId);

    $expected = (new WilsonScore)->lowerBound(up: 9, down: 1);

    expect($stat->up_count)->toBe(9)
        ->and($stat->down_count)->toBe(1)
        ->and($stat->score)->toBe(8)
        // The stored wilson IS the service's number (the formula lives in one place).
        ->and($stat->wilson)->toBeGreaterThan($expected - 1e-9)
        ->and($stat->wilson)->toBeLessThan($expected + 1e-9)
        // ...and matches the independently-pinned reference.
        ->and($stat->wilson)->toBeGreaterThan(0.717555698609 - 1e-9)
        ->and($stat->wilson)->toBeLessThan(0.717555698609 + 1e-9);
});

it('stores wilson 0 for a single down-vote (no positive evidence)', function (): void {
    [, $messageId] = openVotedTopic();

    castVote($messageId, ForumMessageVote::DOWN, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    $stat = ForumMessageVoteStat::query()->findOrFail($messageId);

    // up=0, down=1 -> p=0 -> the lower bound is 0.
    expect($stat->wilson)->toBe(0.0);
});

// ===========================================================================
// AC5 — needs_rerank set true after a vote; stats recomputed in the same write
// ===========================================================================

it('raises needs_rerank and writes the stat row in the same vote write', function (): void {
    [, $messageId] = openVotedTopic();

    // No stat row exists before the first vote.
    expect(ForumMessageVoteStat::query()->count())->toBe(0);

    castVote($messageId, ForumMessageVote::UP, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    $stat = ForumMessageVoteStat::query()->findOrFail($messageId);

    expect($stat->needs_rerank)->toBeTrue()
        ->and($stat->up_count)->toBe(1)
        ->and($stat->last_vote_at)->not->toBeNull();
});

// ===========================================================================
// AC6 — per-viewer myVote on the READ path, BATCHED, correct per distinct viewer
// ===========================================================================

it('projects each viewers own vote on the read path, correct per distinct viewer', function (): void {
    [$channelId, $messageId, $slug] = openVotedTopic();

    // Two distinct members vote in opposite directions; a third member never votes.
    seatVoter($channelId, '9c9491f9-5d1e-14fa-607c-93c8e6da694d');
    seatVoter($channelId, '0e3d4925-8847-312f-1e15-4a2d0100e559');
    seatVoter($channelId, '1639dab9-9e4d-1f67-39d5-3ed3c61531be');

    castVote($messageId, ForumMessageVote::UP, '9c9491f9-5d1e-14fa-607c-93c8e6da694d')->assertOk();
    castVote($messageId, ForumMessageVote::DOWN, '0e3d4925-8847-312f-1e15-4a2d0100e559')->assertOk();

    // Shared aggregate: 1 up, 1 down, score 0.
    $pageFor = fn (string $actorId): TestResponse => test()
        ->getJson(voteUrl('topics.show', ['slug' => $slug]), voteHeaders($actorId))
        ->assertOk();

    $a = $pageFor('9c9491f9-5d1e-14fa-607c-93c8e6da694d');
    $b = $pageFor('0e3d4925-8847-312f-1e15-4a2d0100e559');
    $c = $pageFor('1639dab9-9e4d-1f67-39d5-3ed3c61531be');

    // Viewer A sees A's own up-vote; B sees B's down-vote; the non-voter has NO vote
    // state — the viewer-specific myVote lives in viewer_state only when the viewer
    // voted. viewer-c IS a seated member, so on the forum show path (channelId now
    // threaded into ViewerProjection::forPage) they carry the capabilities overlay;
    // what stays absent is the viewer-SPECIFIC vote block, which is the contract here.
    expect($a->json('posts.data.0.viewer_state.vote.myVote'))->toBe(1)
        ->and($b->json('posts.data.0.viewer_state.vote.myVote'))->toBe(-1)
        ->and($c->json('posts.data.0.viewer_state') ?? [])->not->toHaveKey('vote');

    // ...while the SHARED aggregate rides on the post resource (extra.vote, NOT
    // viewer_state) and is identical for every viewer.
    foreach ([$a, $b, $c] as $page) {
        expect($page->json('posts.data.0.extra.vote.up_count'))->toBe(1)
            ->and($page->json('posts.data.0.extra.vote.down_count'))->toBe(1)
            ->and($page->json('posts.data.0.extra.vote.score'))->toBe(0);
    }

    // Two different actors get DIFFERENT viewer_state.vote on the same page.
    expect($a->json('posts.data.0.viewer_state.vote.myVote'))
        ->not->toBe($b->json('posts.data.0.viewer_state.vote.myVote'));
});

// ===========================================================================
// AC7 — post list keeps flat sequence order (vote-quality sort is deferred to the
// forum ranking slice, which materialises a cursor-addressable rank).
// ===========================================================================

it('keeps the post list in flat newest-first order regardless of votes', function (): void {
    [$channelId, $firstMessageId, $slug] = openVotedTopic();

    seatVoter($channelId, '131b5443-2325-1105-f1fd-1930f1e030e5');

    // Two more posts, strictly increasing timestamps past the 5s slow-mode floor, so
    // the flat (newest-first) order is fully determined: [post 3, post 2, first post].
    // Posts go into the topic's channel on the FORUM space (space=forum on the body),
    // so the replies land in forum_messages, never the default chatom_messages.
    $messageUrl = route('chatom.messages.store', ['channel' => $channelId]);

    Carbon::setTestNow(now()->addSeconds(10));
    $second = test()->postJson($messageUrl, ['body' => 'post 2', 'space' => 'forum'], voteHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))->assertCreated();
    $secondId = (string) $second->json('data.id');

    Carbon::setTestNow(now()->addSeconds(10));
    $third = test()->postJson($messageUrl, ['body' => 'post 3', 'space' => 'forum'], voteHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))->assertCreated();
    $thirdId = (string) $third->json('data.id');
    Carbon::setTestNow();

    // Even though the OLDEST post is the most up-voted, the flat order is by sequence,
    // not by vote quality (best/hot/top ordering arrives in the ranking slice).
    castVote($firstMessageId, ForumMessageVote::UP, '131b5443-2325-1105-f1fd-1930f1e030e5')->assertOk();

    $flat = test()->getJson(voteUrl('topics.show', ['slug' => $slug]), voteHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))->assertOk();
    expect(collect($flat->json('posts.data'))->pluck('id')->all())
        ->toBe([$thirdId, $secondId, $firstMessageId]);
});

// ===========================================================================
// AC8 — authorization: a non-member gets 404 (the post is invisible); self-vote is allowed
// ===========================================================================

it('404s a vote from a non-member of the topic channel, like an unknown post', function (): void {
    [, $messageId] = openVotedTopic();

    castVote($messageId, ForumMessageVote::UP, 'bed945e0-718a-8762-91b2-2dd13f70586a')
        ->assertStatus(404)->assertJsonPath('code', 'message_not_found');

    expect(ForumMessageVote::query()->count())->toBe(0);
});

it('allows the author to vote on their own post (self-vote)', function (): void {
    [, $messageId] = openVotedTopic();

    // owner-1 is the author AND seated as Owner — the author is not special-cased.
    castVote($messageId, ForumMessageVote::UP, '25f2b827-1f7f-fa7e-5a33-96421f54155f')
        ->assertOk()
        ->assertJsonPath('vote.myVote', 1)
        ->assertJsonPath('vote.up_count', 1);
});

it('401s the vote route when no actor can be resolved', function (): void {
    [, $messageId] = openVotedTopic();

    test()->postJson(voteUrl('messages.vote', ['id' => $messageId]), ['value' => 1])
        ->assertStatus(401);
});

it('404s a vote on an unknown message', function (): void {
    castVote('478a8386-de95-2e6b-726d-6b893744e983', ForumMessageVote::UP, '25f2b827-1f7f-fa7e-5a33-96421f54155f')
        ->assertStatus(404);
});

// ===========================================================================
// AC9 — contract: the composite PK / upsert guarantees one row per (post, voter)
// ===========================================================================

it('guarantees one ballot per voter via the composite primary key', function (): void {
    [, $messageId] = openVotedTopic();

    // Two casts of the same direction keep one ballot and its tally.
    castVote($messageId, ForumMessageVote::UP, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();
    expect(ForumMessageVote::query()->count())->toBe(1);

    castVote($messageId, ForumMessageVote::UP, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();
    expect(ForumMessageVote::query()->count())->toBe(1);

    // A second insert path is structurally impossible: the table's primary key is the
    // composite (message_id, member_id), so a duplicate ballot collides and updates.
    $indexes = Schema::getIndexes((new ForumMessageVote)->getTable());
    $primary = collect($indexes)->firstWhere('primary', true);

    expect($primary)->not->toBeNull()
        ->and($primary['columns'])->toEqualCanonicalizing(['message_id', 'member_type', 'member_id']);
});
