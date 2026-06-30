<?php

declare(strict_types=1);

use Chatom\Contracts\Chatable;
use Chatom\Contracts\UserResolver;
use Chatom\Enums\Members\MemberRole;
use Chatom\Forum\Models\ForumMessageVote;
use Chatom\Forum\Models\ForumMessageVoteStat;
use Chatom\Forum\Services\WilsonScore;
use Chatom\Models\Members\ChannelMember;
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
 * Actor wiring mirrors ForumTopicCrudTest: a header-driven UserResolver bound via
 * config('chatom.user.resolver') resolves the acting Chatable from X-Chatom-Actor.
 * openTopic() seats its author as Owner; extra voters are seated as Members so the
 * forum vote gate (membership + InteractWithExtension grant) admits them.
 */
uses(RefreshDatabase::class);

// ---------------------------------------------------------------------------
// Test actor wiring — a header-driven UserResolver bound via config
// ---------------------------------------------------------------------------

function voteActor(string|int $id): Chatable
{
    return new class($id) implements Chatable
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
    $resolver = new class implements UserResolver
    {
        public function resolveFromRequest(Request $request): ?Chatable
        {
            $id = $request->header('X-Chatom-Actor');

            return $id === null || $id === '' ? null : voteActor($id);
        }

        public function resolveById(string|int $id): ?Chatable
        {
            return voteActor($id);
        }
    };

    config()->set('chatom.user.resolver', $resolver::class);
    app()->instance($resolver::class, $resolver);

    // Keep the side-effect pipes silent on Null transports.
    config()->set('chatom.drivers.broadcast', 'null');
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
function openVotedTopic(string|int $authorId = 'owner-1', string $title = 'Vote Topic'): array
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
    ChannelMember::query()->create([
        'channel_id' => $channelId,
        'user_id' => $actorId,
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

    $response = castVote($messageId, ForumMessageVote::UP, 'owner-1')->assertOk();

    $response->assertJsonPath('vote.myVote', 1)
        ->assertJsonPath('vote.score', 1)
        ->assertJsonPath('vote.up_count', 1)
        ->assertJsonPath('vote.down_count', 0);

    // Exactly one ballot row exists, carrying the +1.
    expect(ForumMessageVote::query()->count())->toBe(1);

    $row = ForumMessageVote::query()->first();
    expect((string) $row->message_id)->toBe($messageId)
        ->and((string) $row->member_id)->toBe('owner-1')
        ->and($row->vote)->toBe(1);
});

// ===========================================================================
// AC2 — one-per-user + switch: +1 then -1 leaves ONE row and flips counters
// ===========================================================================

it('switches a vote from up to down keeping exactly one row and flipping counters', function (): void {
    [, $messageId] = openVotedTopic();

    castVote($messageId, ForumMessageVote::UP, 'owner-1')->assertOk();

    expect(ForumMessageVote::query()->count())->toBe(1);

    $switched = castVote($messageId, ForumMessageVote::DOWN, 'owner-1')->assertOk();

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
// AC3 — toggle-off: re-sending the SAME value clears; value=0 clears
// ===========================================================================

it('toggles a vote off when the same value is re-sent', function (): void {
    [, $messageId] = openVotedTopic();

    castVote($messageId, ForumMessageVote::UP, 'owner-1')->assertOk();

    // Re-sending +1 clears the ballot (the button is a pure toggle).
    $cleared = castVote($messageId, ForumMessageVote::UP, 'owner-1')->assertOk();

    expect(ForumMessageVote::query()->count())->toBe(0);

    $cleared->assertJsonPath('vote.myVote', 0)
        ->assertJsonPath('vote.up_count', 0)
        ->assertJsonPath('vote.down_count', 0)
        ->assertJsonPath('vote.score', 0);
});

it('clears a vote when value=0 is sent', function (): void {
    [, $messageId] = openVotedTopic();

    castVote($messageId, ForumMessageVote::DOWN, 'owner-1')->assertOk();
    expect(ForumMessageVote::query()->count())->toBe(1);

    $cleared = castVote($messageId, ForumMessageVote::CLEAR, 'owner-1')->assertOk();

    expect(ForumMessageVote::query()->count())->toBe(0);

    $cleared->assertJsonPath('vote.myVote', 0)
        ->assertJsonPath('vote.up_count', 0)
        ->assertJsonPath('vote.down_count', 0)
        ->assertJsonPath('vote.score', 0);
});

it('422s an out-of-range vote value', function (): void {
    [, $messageId] = openVotedTopic();

    castVote($messageId, 2, 'owner-1')
        ->assertStatus(422)
        ->assertJsonValidationErrors(['value']);

    expect(ForumMessageVote::query()->count())->toBe(0);
});

// ===========================================================================
// AC4 — Wilson is persisted = the service output; aggregate counts are correct
// ===========================================================================

it('persists wilson equal to the WilsonScore service output for the same counts', function (): void {
    [$channelId, $messageId] = openVotedTopic();

    // Seat nine extra members and have all ten vote up, one down — a 9/1 tally.
    foreach (range(1, 9) as $i) {
        seatVoter($channelId, "up-{$i}");
        castVote($messageId, ForumMessageVote::UP, "up-{$i}")->assertOk();
    }
    seatVoter($channelId, 'down-1');
    castVote($messageId, ForumMessageVote::DOWN, 'down-1')->assertOk();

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

    castVote($messageId, ForumMessageVote::DOWN, 'owner-1')->assertOk();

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

    castVote($messageId, ForumMessageVote::UP, 'owner-1')->assertOk();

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
    seatVoter($channelId, 'viewer-a');
    seatVoter($channelId, 'viewer-b');
    seatVoter($channelId, 'viewer-c');

    castVote($messageId, ForumMessageVote::UP, 'viewer-a')->assertOk();
    castVote($messageId, ForumMessageVote::DOWN, 'viewer-b')->assertOk();

    // Shared aggregate: 1 up, 1 down, score 0.
    $pageFor = fn (string $actorId): TestResponse => test()
        ->getJson(voteUrl('topics.show', ['slug' => $slug]), voteHeaders($actorId))
        ->assertOk();

    $a = $pageFor('viewer-a');
    $b = $pageFor('viewer-b');
    $c = $pageFor('viewer-c');

    // Viewer A sees A's own up-vote; B sees B's down-vote; the non-voter has NO vote
    // state — viewer_state stays sparse/null (the projection contract: only the
    // viewer-specific myVote lives in viewer_state, and only when the viewer voted).
    expect($a->json('posts.data.0.viewer_state.vote.myVote'))->toBe(1)
        ->and($b->json('posts.data.0.viewer_state.vote.myVote'))->toBe(-1)
        ->and($c->json('posts.data.0.viewer_state'))->toBeNull();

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
// AC7 — ?sort=best orders by Wilson desc; default keeps flat sequence order
// ===========================================================================

it('orders posts by Wilson desc under ?sort=best and keeps flat order by default', function (): void {
    [$channelId, $firstMessageId, $slug] = openVotedTopic();

    seatVoter($channelId, 'voter-1');
    seatVoter($channelId, 'voter-2');

    // Two more posts, strictly increasing timestamps past the 5s slow-mode floor, so
    // the flat (newest-first) order is fully determined: [post 3, post 2, first post].
    $messageUrl = route('chatom.messages.store', ['channel' => $channelId]);

    Carbon::setTestNow(now()->addSeconds(10));
    $second = test()->postJson($messageUrl, ['body' => 'post 2'], voteHeaders('owner-1'))->assertCreated();
    $secondId = (string) $second->json('data.id');

    Carbon::setTestNow(now()->addSeconds(10));
    $third = test()->postJson($messageUrl, ['body' => 'post 3'], voteHeaders('owner-1'))->assertCreated();
    $thirdId = (string) $third->json('data.id');
    Carbon::setTestNow();

    // Make the OLDEST post (the first post) the best-ranked: 2 up votes, 0 down.
    castVote($firstMessageId, ForumMessageVote::UP, 'voter-1')->assertOk();
    castVote($firstMessageId, ForumMessageVote::UP, 'voter-2')->assertOk();

    // The middle post gets a single up-vote (positive but weaker Wilson than 2/0).
    castVote($secondId, ForumMessageVote::UP, 'voter-1')->assertOk();

    // post 3 stays unvoted (no stat row, wilson coalesced to 0 -> sinks last).

    // Default (no sort) is flat newest-first.
    $flat = test()->getJson(voteUrl('topics.show', ['slug' => $slug]), voteHeaders('owner-1'))->assertOk();
    expect(collect($flat->json('posts.data'))->pluck('id')->all())
        ->toBe([$thirdId, $secondId, $firstMessageId]);

    // ?sort=best orders by Wilson desc: first post (2/0) > second (1/0) > third (0/0).
    $best = test()->getJson(
        voteUrl('topics.show', ['slug' => $slug]).'?sort=best',
        voteHeaders('owner-1'),
    )->assertOk();

    expect(collect($best->json('posts.data'))->pluck('id')->all())
        ->toBe([$firstMessageId, $secondId, $thirdId]);
});

// ===========================================================================
// AC8 — authorization: a non-member gets 403; self-vote is allowed
// ===========================================================================

it('403s a vote from a non-member of the topic channel', function (): void {
    [, $messageId] = openVotedTopic();

    castVote($messageId, ForumMessageVote::UP, 'outsider')
        ->assertStatus(403);

    expect(ForumMessageVote::query()->count())->toBe(0);
});

it('allows the author to vote on their own post (self-vote)', function (): void {
    [, $messageId] = openVotedTopic();

    // owner-1 is the author AND seated as Owner — the author is not special-cased.
    castVote($messageId, ForumMessageVote::UP, 'owner-1')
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
    castVote('no-such-message', ForumMessageVote::UP, 'owner-1')
        ->assertStatus(404);
});

// ===========================================================================
// AC9 — contract: the composite PK / upsert guarantees one row per (post, voter)
// ===========================================================================

it('guarantees one ballot per voter via the composite primary key', function (): void {
    [, $messageId] = openVotedTopic();

    // Two casts of the SAME direction by the same voter never create two rows: the
    // first inserts, the second (toggle-off) deletes — never a second insert.
    castVote($messageId, ForumMessageVote::UP, 'owner-1')->assertOk();
    expect(ForumMessageVote::query()->count())->toBe(1);

    castVote($messageId, ForumMessageVote::UP, 'owner-1')->assertOk();
    expect(ForumMessageVote::query()->count())->toBe(0);

    // A second insert path is structurally impossible: the table's primary key is the
    // composite (message_id, member_id), so a duplicate ballot collides and updates.
    $indexes = Schema::getIndexes(ForumMessageVote::TABLE);
    $primary = collect($indexes)->firstWhere('primary', true);

    expect($primary)->not->toBeNull()
        ->and($primary['columns'])->toEqualCanonicalizing(['message_id', 'member_id']);
});
