<?php

declare(strict_types=1);

use Chatom\Contracts\Chatable;
use Chatom\Contracts\UserResolver;
use Chatom\Enums\Members\MemberRole;
use Chatom\Enums\Messages\MessageStatus;
use Chatom\Enums\Messages\MessageType;
use Chatom\Forum\Models\Moderation\ForumFlag;
use Chatom\Forum\Models\Moderation\ForumModerationAction;
use Chatom\Forum\Models\Panel\ForumChannel;
use Chatom\Forum\Models\Panel\ForumMember;
use Chatom\Forum\Models\Panel\ForumMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;

/**
 * Slice forum-7a (post-hoc moderation) end-to-end against the real registered routes
 * (chatom.forum.messages.flag/hide/restore, chatom.forum.topics.flags,
 * chatom.forum.flags.resolve) and the read path (GET /forum/topics/{slug}) on
 * SQLite + Null drivers.
 *
 * Drives the full vertical for the five acceptance areas:
 *   1. FLAG — a seated member records a forum_flags row; membership gate (403/401);
 *      once-per-user idempotent upsert (second flag refreshes the SAME row); a post
 *      outside any forum topic is rejected.
 *   2. HIDE — a moderator (DeleteAnyMessage) flips the status to Hidden, appends a
 *      forum_moderation audit row (prev->new, actor), resolves open flags; a plain
 *      member is 403; re-hiding an already-hidden post is 422.
 *   3. RESTORE — a moderator reverts the status to the hide audit's prev_status +
 *      appends an audit row; restoring a non-hidden post is 422; a non-mod is 403.
 *   4. VISIBILITY — a hidden post drops out of a non-moderator's topic page but stays
 *      on a moderator's, and the cursor stays stable across the hidden row.
 *   5. FLAG QUEUE — the open-flag queue is grant-gated (non-mod 403); resolve marks a
 *      flag resolved (grant-gated), an already-resolved flag is 422, and a flag
 *      auto-resolved by hide never reappears.
 *
 * Actor wiring mirrors ForumVoteTest / ForumAcceptAnswerTest: a header-driven
 * UserResolver bound via config('chatom.user.resolver') resolves the acting Chatable
 * from X-Chatom-Actor. openModTopic() seats its author as Owner (the store path seats
 * the creator, who therefore holds DeleteAnyMessage); extra actors are seated
 * explicitly in the forum panel roster with the role their scenario needs.
 */
uses(RefreshDatabase::class);

// ---------------------------------------------------------------------------
// Test actor wiring — a header-driven UserResolver bound via config
// ---------------------------------------------------------------------------

function modActor(string|int $id): Chatable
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

            return $id === null || $id === '' ? null : modActor($id);
        }

        public function resolveById(string|int $id): ?Chatable
        {
            return modActor($id);
        }
    };

    config()->set('chatom.user.resolver', $resolver::class);
    app()->instance($resolver::class, $resolver);

    // Keep the side-effect pipes silent on Null transports.
    config()->set('chatom.drivers.broadcast', 'null');
});

afterEach(function (): void {
    // postModReply advances the clock past the slow-mode floor; reset it so the fixed
    // test time never leaks into the next test.
    Carbon::setTestNow();
});

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/**
 * @return array<string, string>
 */
function modHeaders(string|int $actorId): array
{
    return ['X-Chatom-Actor' => (string) $actorId];
}

function modUrl(string $name, array $parameters = []): string
{
    return route('chatom.forum.'.$name, $parameters);
}

/**
 * Open a topic over HTTP and return [channelId, firstMessageId, slug]. The author is
 * seated as Owner by the store path, so it holds DeleteAnyMessage — the moderator seat.
 *
 * @return array{0: string, 1: string, 2: string}
 */
function openModTopic(string|int $authorId = 'owner-1', string $title = 'Moderation Topic'): array
{
    $created = test()->postJson(
        modUrl('topics.store'),
        ['title' => $title, 'body' => 'first post'],
        modHeaders($authorId),
    )->assertCreated();

    return [
        (string) $created->json('data.channel_id'),
        (string) $created->json('data.first_message_id'),
        (string) $created->json('data.slug'),
    ];
}

/**
 * Seat an actor on a channel with the given role in the forum panel roster so the
 * moderation gates (membership; membership + DeleteAnyMessage) read it.
 */
function seatMember(string $channelId, string|int $actorId, MemberRole $role = MemberRole::Member): void
{
    ForumMember::query()->create([
        'channel_id' => $channelId,
        'user_id' => $actorId,
        'channel_role' => $role,
        'joined_at' => now(),
        'notifications' => true,
    ]);
}

/**
 * Post an extra reply into a forum channel and return its message id. The forum_topic
 * type carries a 5s slow-mode floor, so each reply advances the clock past it.
 */
function postModReply(string $channelId, string $body, string|int $actorId): string
{
    Carbon::setTestNow(now()->addSeconds(10));

    $reply = test()->postJson(
        route('chatom.messages.store', ['channel' => $channelId]),
        ['body' => $body, 'panel' => 'forum'],
        modHeaders($actorId),
    )->assertCreated();

    return (string) $reply->json('data.id');
}

function flagPost(string $messageId, string $reason, string|int $actorId): TestResponse
{
    return test()->postJson(
        modUrl('messages.flag', ['id' => $messageId]),
        ['reason' => $reason],
        modHeaders($actorId),
    );
}

function hidePost(string $messageId, string|int $actorId, array $payload = []): TestResponse
{
    return test()->postJson(
        modUrl('messages.hide', ['id' => $messageId]),
        $payload,
        modHeaders($actorId),
    );
}

function restorePost(string $messageId, string|int $actorId): TestResponse
{
    return test()->postJson(
        modUrl('messages.restore', ['id' => $messageId]),
        [],
        modHeaders($actorId),
    );
}

function flagQueue(string $slug, string|int $actorId): TestResponse
{
    return test()->getJson(modUrl('topics.flags', ['slug' => $slug]), modHeaders($actorId));
}

function resolveFlag(string $flagId, string|int $actorId): TestResponse
{
    return test()->postJson(modUrl('flags.resolve', ['id' => $flagId]), [], modHeaders($actorId));
}

// ===========================================================================
// route registration
// ===========================================================================

it('registers the forum moderation routes under the chatom prefix', function (): void {
    expect(modUrl('messages.flag', ['id' => 'abc']))->toContain('forum/messages/abc/flag')
        ->and(modUrl('messages.hide', ['id' => 'abc']))->toContain('forum/messages/abc/hide')
        ->and(modUrl('messages.restore', ['id' => 'abc']))->toContain('forum/messages/abc/restore')
        ->and(modUrl('topics.flags', ['slug' => 't']))->toContain('forum/topics/t/flags')
        ->and(modUrl('flags.resolve', ['id' => 'abc']))->toContain('forum/flags/abc/resolve');
});

// ===========================================================================
// AC1 — FLAG
// ===========================================================================

it('records a forum_flags row when a seated member flags a post', function (): void {
    [$channelId, $firstMessageId] = openModTopic();

    seatMember($channelId, 'member-1');

    flagPost($firstMessageId, 'spam', 'member-1')
        ->assertCreated()
        ->assertJsonPath('data.message_id', $firstMessageId)
        ->assertJsonPath('data.flagger_member_id', 'member-1')
        ->assertJsonPath('data.reason', 'spam')
        ->assertJsonPath('data.resolved_at', null);

    expect(ForumFlag::query()->count())->toBe(1);

    $flag = ForumFlag::query()->first();
    expect((string) $flag->message_id)->toBe($firstMessageId)
        ->and((string) $flag->flagger_member_id)->toBe('member-1')
        ->and($flag->reason)->toBe('spam')
        ->and($flag->resolved_at)->toBeNull();
});

it('403s a flag from a non-member of the topic channel', function (): void {
    [, $firstMessageId] = openModTopic();

    flagPost($firstMessageId, 'spam', 'outsider')->assertStatus(403);

    expect(ForumFlag::query()->count())->toBe(0);
});

it('401s the flag route when no actor can be resolved', function (): void {
    [, $firstMessageId] = openModTopic();

    test()->postJson(modUrl('messages.flag', ['id' => $firstMessageId]), ['reason' => 'spam'])
        ->assertStatus(401);

    expect(ForumFlag::query()->count())->toBe(0);
});

it('422s a flag with no reason', function (): void {
    [$channelId, $firstMessageId] = openModTopic();

    seatMember($channelId, 'member-1');

    flagPost($firstMessageId, '', 'member-1')
        ->assertStatus(422)
        ->assertJsonValidationErrors(['reason']);

    expect(ForumFlag::query()->count())->toBe(0);
});

it('treats a second flag by the same member as an idempotent refresh of the one row', function (): void {
    [$channelId, $firstMessageId] = openModTopic();

    seatMember($channelId, 'member-1');

    $first = flagPost($firstMessageId, 'spam', 'member-1')->assertCreated();
    $flagId = (string) $first->json('data.id');

    expect(ForumFlag::query()->count())->toBe(1);

    // A second flag by the SAME reporter updates the same row (new reason), never a
    // second report — the once-per-user unique (message_id, flagger_member_id).
    $second = flagPost($firstMessageId, 'now it is abuse', 'member-1')->assertCreated();

    expect(ForumFlag::query()->count())->toBe(1)
        ->and((string) $second->json('data.id'))->toBe($flagId);

    $flag = ForumFlag::query()->firstOrFail();
    expect($flag->reason)->toBe('now it is abuse');
});

it('re-opens a resolved flag when the same member re-flags the post', function (): void {
    [$channelId, $firstMessageId] = openModTopic();

    seatMember($channelId, 'member-1');

    $first = flagPost($firstMessageId, 'spam', 'member-1')->assertCreated();
    $flagId = (string) $first->json('data.id');

    // Owner resolves the flag directly.
    resolveFlag($flagId, 'owner-1')->assertNoContent();
    expect(ForumFlag::query()->findOrFail($flagId)->resolved_at)->not->toBeNull();

    // The same member re-flags — the once-per-user row re-opens (resolved_at cleared).
    flagPost($firstMessageId, 'still spam', 'member-1')->assertCreated();

    expect(ForumFlag::query()->count())->toBe(1)
        ->and(ForumFlag::query()->findOrFail($flagId)->resolved_at)->toBeNull();
});

it('two distinct members flagging the same post record two separate rows', function (): void {
    [$channelId, $firstMessageId] = openModTopic();

    seatMember($channelId, 'member-1');
    seatMember($channelId, 'member-2');

    flagPost($firstMessageId, 'a', 'member-1')->assertCreated();
    flagPost($firstMessageId, 'b', 'member-2')->assertCreated();

    // The once-per-user rule is per reporter — two reporters, two open flags.
    expect(ForumFlag::query()->where('message_id', $firstMessageId)->count())->toBe(2);
});

it('422s flagging a message that does not belong to a forum topic', function (): void {
    // A forum-panel post on a forum-panel channel that is NOT registered as a forum
    // TOPIC (no forum_topics row). The controller resolves it fine on the forum panel
    // (so it is not a 404), the flagger is a seated member (so it is not a 403), but the
    // Action's belonging guard (findByChannelId returns null) rejects it with a 422.
    $channel = ForumChannel::query()->create([
        'type' => 'forum_topic',
        'created_by' => 'owner-1',
    ]);

    $message = ForumMessage::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_id' => 'owner-1',
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
    ]);

    seatMember((string) $channel->getKey(), 'member-1', MemberRole::Member);

    flagPost((string) $message->getKey(), 'spam', 'member-1')
        ->assertStatus(422)
        ->assertJsonValidationErrors(['message_id']);

    expect(ForumFlag::query()->count())->toBe(0);
});

it('404s a flag on a wholly unknown message', function (): void {
    flagPost('no-such-message', 'spam', 'owner-1')->assertStatus(404);
});

// ===========================================================================
// AC2 — HIDE (moderator)
// ===========================================================================

it('hides a post as a moderator: status Hidden, audit row, open flags resolved', function (): void {
    [$channelId, $firstMessageId] = openModTopic();

    // A member flags the first post; then the owner (moderator) hides it.
    seatMember($channelId, 'member-1');
    $flagResponse = flagPost($firstMessageId, 'spam', 'member-1')->assertCreated();
    $flagId = (string) $flagResponse->json('data.id');

    hidePost($firstMessageId, 'owner-1', ['reason_code' => 'abuse', 'note' => 'gone'])
        ->assertOk()
        ->assertJsonPath('data.status', MessageStatus::Hidden->value);

    // The message status is Hidden.
    $message = ForumMessage::query()->findOrFail($firstMessageId);
    expect($message->status)->toBe(MessageStatus::Hidden);

    // Exactly one hide audit row: prev_status -> Hidden, actor, reason/note captured.
    $audit = ForumModerationAction::query()
        ->where('message_id', $firstMessageId)
        ->where('action', ForumModerationAction::ACTION_HIDE)
        ->get();

    expect($audit)->toHaveCount(1);

    $row = $audit->first();
    expect($row->new_status)->toBe(MessageStatus::Hidden->value)
        ->and($row->prev_status)->toBe(MessageStatus::Sent->value)
        ->and((string) $row->actor_id)->toBe('owner-1')
        ->and($row->reason_code)->toBe('abuse')
        ->and($row->note)->toBe('gone');

    // The open flag on the post was resolved as a side effect of the hide.
    expect(ForumFlag::query()->findOrFail($flagId)->resolved_at)->not->toBeNull();
});

it('403s a hide from a member without the DeleteAnyMessage grant', function (): void {
    [$channelId, $firstMessageId] = openModTopic();

    // A plain Member lacks DeleteAnyMessage in the forum_topic matrix.
    seatMember($channelId, 'member-1', MemberRole::Member);

    hidePost($firstMessageId, 'member-1')->assertStatus(403);

    // Nothing changed: still Sent, no audit row.
    expect(ForumMessage::query()->findOrFail($firstMessageId)->status)->toBe(MessageStatus::Sent)
        ->and(ForumModerationAction::query()->count())->toBe(0);
});

it('403s a hide from a non-member', function (): void {
    [, $firstMessageId] = openModTopic();

    hidePost($firstMessageId, 'outsider')->assertStatus(403);

    expect(ForumMessage::query()->findOrFail($firstMessageId)->status)->toBe(MessageStatus::Sent);
});

it('allows a seated Moderator (holding DeleteAnyMessage) to hide a post', function (): void {
    [$channelId, $firstMessageId] = openModTopic();

    seatMember($channelId, 'mod-1', MemberRole::Moderator);

    hidePost($firstMessageId, 'mod-1')
        ->assertOk()
        ->assertJsonPath('data.status', MessageStatus::Hidden->value);

    expect(ForumMessage::query()->findOrFail($firstMessageId)->status)->toBe(MessageStatus::Hidden);
});

it('422s re-hiding an already-hidden post', function (): void {
    [, $firstMessageId] = openModTopic();

    hidePost($firstMessageId, 'owner-1')->assertOk();

    hidePost($firstMessageId, 'owner-1')
        ->assertStatus(422)
        ->assertJsonValidationErrors(['message_id']);

    // Still exactly one hide audit row — the rejected second hide added nothing.
    expect(ForumModerationAction::query()
        ->where('action', ForumModerationAction::ACTION_HIDE)
        ->count())->toBe(1);
});

// ===========================================================================
// AC3 — RESTORE (moderator)
// ===========================================================================

it('restores a hidden post to its prior visible status and appends an audit row', function (): void {
    [$channelId, $firstMessageId] = openModTopic();

    // Put the post in a known visible status other than the default so restore proves
    // it reverts to the ACTUAL prior value, not a hardcoded 'sent'.
    ForumMessage::query()->whereKey($firstMessageId)->update(['status' => MessageStatus::Read->value]);

    hidePost($firstMessageId, 'owner-1')->assertOk();
    expect(ForumMessage::query()->findOrFail($firstMessageId)->status)->toBe(MessageStatus::Hidden);

    restorePost($firstMessageId, 'owner-1')
        ->assertOk()
        ->assertJsonPath('data.status', MessageStatus::Read->value);

    // Reverted to the pre-hide value read from the hide audit's prev_status.
    expect(ForumMessage::query()->findOrFail($firstMessageId)->status)->toBe(MessageStatus::Read);

    // A restore audit row was appended: Hidden -> Read, actor.
    $restore = ForumModerationAction::query()
        ->where('message_id', $firstMessageId)
        ->where('action', ForumModerationAction::ACTION_RESTORE)
        ->get();

    expect($restore)->toHaveCount(1);

    $row = $restore->first();
    expect($row->prev_status)->toBe(MessageStatus::Hidden->value)
        ->and($row->new_status)->toBe(MessageStatus::Read->value)
        ->and((string) $row->actor_id)->toBe('owner-1');
});

it('422s restoring a post that is not hidden', function (): void {
    [, $firstMessageId] = openModTopic();

    restorePost($firstMessageId, 'owner-1')
        ->assertStatus(422)
        ->assertJsonValidationErrors(['message_id']);

    expect(ForumModerationAction::query()
        ->where('action', ForumModerationAction::ACTION_RESTORE)
        ->count())->toBe(0);
});

it('403s a restore from a member without the DeleteAnyMessage grant', function (): void {
    [$channelId, $firstMessageId] = openModTopic();

    hidePost($firstMessageId, 'owner-1')->assertOk();

    seatMember($channelId, 'member-1', MemberRole::Member);

    restorePost($firstMessageId, 'member-1')->assertStatus(403);

    // Still hidden — the denied restore changed nothing.
    expect(ForumMessage::query()->findOrFail($firstMessageId)->status)->toBe(MessageStatus::Hidden);
});

// ===========================================================================
// AC4 — VISIBILITY on the topic read path
// ===========================================================================

it('excludes a hidden post from a non-moderator page but includes it for a moderator', function (): void {
    [$channelId, $firstMessageId, $slug] = openModTopic();

    $reply = postModReply($channelId, 'second post', 'owner-1');

    // Seat a plain member (non-moderator viewer).
    seatMember($channelId, 'member-1', MemberRole::Member);

    hidePost($firstMessageId, 'owner-1')->assertOk();

    // Non-moderator viewer: the hidden post is gone, the visible one stays.
    $memberIds = collect(
        flagQueueViewerPosts($slug, 'member-1'),
    )->all();

    expect($memberIds)->toContain($reply)
        ->and($memberIds)->not->toContain($firstMessageId);

    // Moderator viewer: the hidden post is present alongside the visible one.
    $ownerIds = collect(
        flagQueueViewerPosts($slug, 'owner-1'),
    )->all();

    expect($ownerIds)->toContain($reply)
        ->and($ownerIds)->toContain($firstMessageId);
});

it('keeps cursor pagination stable across a now-hidden post for a non-moderator', function (): void {
    [$channelId, $firstMessageId, $slug] = openModTopic();

    // A seated, non-moderator viewer (plain member: view yes, moderate no).
    seatMember($channelId, 'reader-1', MemberRole::Member);

    // Build a deterministic newest-first sequence: p1(first), p2, p3, p4.
    $p2 = postModReply($channelId, 'post 2', 'owner-1');
    $p3 = postModReply($channelId, 'post 3', 'owner-1');
    $p4 = postModReply($channelId, 'post 4', 'owner-1');

    // Hide a MIDDLE post (p3) so the visible set is [p4, p2, p1] newest-first.
    hidePost($p3, 'owner-1')->assertOk();

    // Page the non-moderator viewer 2 at a time and walk the cursor to exhaustion.
    $seen = [];
    $cursor = null;

    do {
        $params = ['slug' => $slug, 'limit' => 2];

        if ($cursor !== null) {
            $params['cursor'] = $cursor;
        }

        $page = test()->getJson(modUrl('topics.show', $params), modHeaders('reader-1'))
            ->assertOk();

        foreach ((array) $page->json('posts.data') as $post) {
            $seen[] = (string) $post['id'];
        }

        $cursor = $page->json('posts.meta.next_cursor');
    } while ($cursor !== null);

    // The visible set, in newest-first order, with NO skips and NO duplicates and the
    // hidden p3 never surfacing.
    expect($seen)->toBe([$p4, $p2, $firstMessageId])
        ->and($seen)->not->toContain($p3)
        ->and(count($seen))->toBe(count(array_unique($seen)));
});

// ===========================================================================
// AC5 — FLAG QUEUE
// ===========================================================================

it('lists only open flags in the topic queue for a moderator', function (): void {
    [$channelId, $firstMessageId, $slug] = openModTopic();

    $reply = postModReply($channelId, 'second post', 'owner-1');

    seatMember($channelId, 'member-1');
    seatMember($channelId, 'member-2');

    $openFlag = flagPost($firstMessageId, 'spam', 'member-1')->assertCreated();
    $toResolve = flagPost($reply, 'noise', 'member-2')->assertCreated();

    // Resolve one flag directly — it must drop out of the queue.
    resolveFlag((string) $toResolve->json('data.id'), 'owner-1')->assertNoContent();

    $queue = flagQueue($slug, 'owner-1')->assertOk();

    $ids = collect($queue->json('data'))->pluck('id')->map(fn ($v) => (string) $v)->all();

    expect($ids)->toContain((string) $openFlag->json('data.id'))
        ->and($ids)->not->toContain((string) $toResolve->json('data.id'));
});

it('403s the flag queue for a non-moderator member', function (): void {
    [$channelId, , $slug] = openModTopic();

    seatMember($channelId, 'member-1', MemberRole::Member);

    flagQueue($slug, 'member-1')->assertStatus(403);
});

it('403s the flag queue for a non-member', function (): void {
    [, , $slug] = openModTopic();

    flagQueue($slug, 'outsider')->assertStatus(403);
});

it('resolves a single open flag as a moderator', function (): void {
    [$channelId, $firstMessageId] = openModTopic();

    seatMember($channelId, 'member-1');
    $flag = flagPost($firstMessageId, 'spam', 'member-1')->assertCreated();
    $flagId = (string) $flag->json('data.id');

    resolveFlag($flagId, 'owner-1')->assertNoContent();

    $resolved = ForumFlag::query()->findOrFail($flagId);
    expect($resolved->resolved_at)->not->toBeNull()
        ->and((string) $resolved->resolved_by_member_id)->toBe('owner-1');

    // A resolve_flag audit row was appended (no status transition).
    expect(ForumModerationAction::query()
        ->where('message_id', $firstMessageId)
        ->where('action', ForumModerationAction::ACTION_RESOLVE_FLAG)
        ->count())->toBe(1);
});

it('403s resolving a flag as a non-moderator member', function (): void {
    [$channelId, $firstMessageId] = openModTopic();

    seatMember($channelId, 'member-1');
    $flag = flagPost($firstMessageId, 'spam', 'member-1')->assertCreated();
    $flagId = (string) $flag->json('data.id');

    resolveFlag($flagId, 'member-1')->assertStatus(403);

    expect(ForumFlag::query()->findOrFail($flagId)->resolved_at)->toBeNull();
});

it('422s resolving an already-resolved flag', function (): void {
    [$channelId, $firstMessageId] = openModTopic();

    seatMember($channelId, 'member-1');
    $flag = flagPost($firstMessageId, 'spam', 'member-1')->assertCreated();
    $flagId = (string) $flag->json('data.id');

    resolveFlag($flagId, 'owner-1')->assertNoContent();

    resolveFlag($flagId, 'owner-1')
        ->assertStatus(422)
        ->assertJsonValidationErrors(['flag']);
});

it('does not resurface a flag auto-resolved by a hide', function (): void {
    [$channelId, $firstMessageId, $slug] = openModTopic();

    seatMember($channelId, 'member-1', MemberRole::Member);
    $flag = flagPost($firstMessageId, 'spam', 'member-1')->assertCreated();
    $flagId = (string) $flag->json('data.id');

    // The queue shows the open flag before the hide.
    $before = collect(flagQueue($slug, 'owner-1')->assertOk()->json('data'))
        ->pluck('id')->map(fn ($v) => (string) $v)->all();
    expect($before)->toContain($flagId);

    // Hiding the post auto-resolves its open flags...
    hidePost($firstMessageId, 'owner-1')->assertOk();

    // ...so the queue no longer lists it, and it stays gone.
    $after = collect(flagQueue($slug, 'owner-1')->assertOk()->json('data'))
        ->pluck('id')->map(fn ($v) => (string) $v)->all();

    expect($after)->not->toContain($flagId)
        ->and(ForumFlag::query()->findOrFail($flagId)->resolved_at)->not->toBeNull();

    // Restoring the post does NOT re-open the resolved flag.
    restorePost($firstMessageId, 'owner-1')->assertOk();

    $afterRestore = collect(flagQueue($slug, 'owner-1')->assertOk()->json('data'))
        ->pluck('id')->map(fn ($v) => (string) $v)->all();

    expect($afterRestore)->not->toContain($flagId);
});

// ===========================================================================
// AC5 — FLAG QUEUE — regression: flags on OLDER posts (page 2+) must surface
// ===========================================================================

// Regression guard for commit 5898c3d. The per-topic flag queue used to be built from
// the FIRST PAGE of the topic's post ids (chatom.messages()->history(limit)), so a flag
// on an OLDER post — one that falls off that newest-first first page — was silently
// MISSED. The fix scopes the queue by CHANNEL (JOIN forum_flags -> forum panel messages
// on channel_id), so an older post's flag surfaces regardless of how many posts precede
// it. These tests pin exactly that.
//
// Kept cheap and deterministic: instead of posting 50+ posts to overflow the 50-post
// default page, the queue is hit with a SMALL ?limit. Under the OLD code that same
// ?limit also bounded the post-history first page, so the oldest post fell off it — the
// bug reproduces with only a handful of posts.

it('surfaces a flag on the OLDEST post even when it falls off the post-history first page', function (): void {
    [$channelId, $firstMessageId, $slug] = openModTopic();

    seatMember($channelId, 'member-1', MemberRole::Member);

    // Newest-first post history is [p3, p2, p1(first)]. The first post is the OLDEST.
    postModReply($channelId, 'post 2', 'owner-1');
    postModReply($channelId, 'post 3', 'owner-1');

    // Flag ONLY the oldest post — the one the old first-page-only queue would drop when
    // the first page holds fewer posts than the topic has.
    $flag = flagPost($firstMessageId, 'spam', 'member-1')->assertCreated();
    $flagId = (string) $flag->json('data.id');

    // Hit the queue with ?limit=1. Under the OLD code this same limit bounded the
    // post-history first page to just the NEWEST post (p3), so the oldest post's flag was
    // never in scope. Under the fix the queue is channel-scoped, so it surfaces.
    $queue = test()->getJson(modUrl('topics.flags', ['slug' => $slug]).'?limit=1', modHeaders('owner-1'))
        ->assertOk();

    $ids = collect($queue->json('data'))->pluck('id')->map(fn ($v) => (string) $v)->all();

    expect($ids)->toContain($flagId);
});

it('reaches open flags on posts across queue pages via the cursor (older posts included)', function (): void {
    [$channelId, $firstMessageId, $slug] = openModTopic();

    seatMember($channelId, 'member-1', MemberRole::Member);

    // Three posts, oldest-first p1(first), p2, p3. Flag EVERY post so there is an open
    // flag on the oldest (p1) as well as the newer ones.
    $p2 = postModReply($channelId, 'post 2', 'owner-1');
    $p3 = postModReply($channelId, 'post 3', 'owner-1');

    // Flag order sets the newest-first queue order by created_at: f(p1) is oldest flag,
    // then f(p2), then f(p3). Each flagPost is a distinct instant (openModTopic/postModReply
    // advance the clock), so the (created_at, id) cursor key is total.
    $fFirst = (string) flagPost($firstMessageId, 'a', 'member-1')->assertCreated()->json('data.id');
    Carbon::setTestNow(now()->addSeconds(10));
    $fP2 = (string) flagPost($p2, 'b', 'member-1')->assertCreated()->json('data.id');
    Carbon::setTestNow(now()->addSeconds(10));
    $fP3 = (string) flagPost($p3, 'c', 'member-1')->assertCreated()->json('data.id');

    // Walk the queue one flag per page to exhaustion — every open flag, on new AND old
    // posts, must be reachable through the cursor with no skips and no duplicates.
    $seen = [];
    $cursor = null;

    do {
        $url = modUrl('topics.flags', ['slug' => $slug]).'?limit=1';

        if ($cursor !== null) {
            $url .= '&cursor='.$cursor;
        }

        $page = test()->getJson($url, modHeaders('owner-1'))->assertOk();

        foreach ((array) $page->json('data') as $row) {
            $seen[] = (string) $row['id'];
        }

        $cursor = $page->json('meta.next_cursor');
    } while ($cursor !== null);

    // Newest-first over the flags' OWN created_at: f(p3), f(p2), f(p1) — the oldest post's
    // flag last but PRESENT, no skips, no dups.
    expect($seen)->toBe([$fP3, $fP2, $fFirst])
        ->and($seen)->toContain($fFirst)
        ->and(count($seen))->toBe(count(array_unique($seen)));
});

it('drops a resolved flag out of the cursor-paged queue while older open flags remain', function (): void {
    [$channelId, $firstMessageId, $slug] = openModTopic();

    seatMember($channelId, 'member-1', MemberRole::Member);

    $p2 = postModReply($channelId, 'post 2', 'owner-1');
    $p3 = postModReply($channelId, 'post 3', 'owner-1');

    $fFirst = (string) flagPost($firstMessageId, 'a', 'member-1')->assertCreated()->json('data.id');
    Carbon::setTestNow(now()->addSeconds(10));
    $fP2 = (string) flagPost($p2, 'b', 'member-1')->assertCreated()->json('data.id');
    Carbon::setTestNow(now()->addSeconds(10));
    $fP3 = (string) flagPost($p3, 'c', 'member-1')->assertCreated()->json('data.id');

    // Resolve the NEWEST flag (on p3) — it must drop out of the paged queue, while the
    // older open flags (including the oldest post's) stay reachable across pages.
    resolveFlag($fP3, 'owner-1')->assertNoContent();

    $seen = [];
    $cursor = null;

    do {
        $url = modUrl('topics.flags', ['slug' => $slug]).'?limit=1';

        if ($cursor !== null) {
            $url .= '&cursor='.$cursor;
        }

        $page = test()->getJson($url, modHeaders('owner-1'))->assertOk();

        foreach ((array) $page->json('data') as $row) {
            $seen[] = (string) $row['id'];
        }

        $cursor = $page->json('meta.next_cursor');
    } while ($cursor !== null);

    expect($seen)->toBe([$fP2, $fFirst])
        ->and($seen)->not->toContain($fP3)
        ->and($seen)->toContain($fFirst);
});

// ---------------------------------------------------------------------------
// Read-path helper: the post ids of a topic page for a given viewer, in order.
// ---------------------------------------------------------------------------

/**
 * @return array<int, string>
 */
function flagQueueViewerPosts(string $slug, string|int $actorId): array
{
    $page = test()->getJson(modUrl('topics.show', ['slug' => $slug]), modHeaders($actorId))
        ->assertOk();

    return collect($page->json('posts.data'))
        ->pluck('id')
        ->map(static fn ($id): string => (string) $id)
        ->all();
}
