<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\Internal\Models\ForumChannel;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Moderation\Internal\Models\ForumFlag;
use Chatom\Forum\Moderation\Internal\Models\ForumModerationAction;
use Chatom\Forum\Topics\Internal\Persistence\ForumTopicReadRepository;
use Chatom\Members\Enums\MemberRole;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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
 * ActorProvider bound via config('chatom.user.resolver') resolves the acting Actor
 * from X-Chatom-Actor. openModTopic() seats its author as Owner (the store path seats
 * the creator, who therefore holds DeleteAnyMessage); extra actors are seated
 * explicitly in the forum space roster with the role their scenario needs.
 */
uses(RefreshDatabase::class);

// ---------------------------------------------------------------------------
// Test actor wiring — a header-driven ActorProvider bound via config
// ---------------------------------------------------------------------------

function modActor(string|int $id): Actor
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

            return $id === null || $id === '' ? null : modActor($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return modActor($id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);

    // Keep the side-effect pipes silent on Null transports.
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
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
function openModTopic(string|int $authorId = '25f2b827-1f7f-fa7e-5a33-96421f54155f', string $title = 'Moderation Topic'): array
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
 * Seat an actor on a channel with the given role in the forum space roster so the
 * moderation gates (membership; membership + DeleteAnyMessage) read it.
 */
function seatMember(string $channelId, string|int $actorId, MemberRole $role = MemberRole::Member): void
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
function postModReply(string $channelId, string $body, string|int $actorId): string
{
    Carbon::setTestNow(now()->addSeconds(10));

    $reply = test()->postJson(
        route('chatom.messages.store', ['channel' => $channelId]),
        ['body' => $body, 'space' => 'forum'],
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
    if (! array_key_exists('revision', $payload)) {
        $revision = ForumMessage::query()->find($messageId)?->revision;
        $payload['revision'] = is_numeric($revision) ? (int) $revision : 1;
    }

    return test()->postJson(
        modUrl('messages.hide', ['id' => $messageId]),
        $payload,
        modHeaders($actorId),
    );
}

function restorePost(string $messageId, string|int $actorId, ?int $revision = null): TestResponse
{
    return test()->postJson(
        modUrl('messages.restore', ['id' => $messageId]),
        ['revision' => $revision ?? (int) (ForumMessage::query()->find($messageId)?->revision ?? 1)],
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

    seatMember($channelId, '717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    flagPost($firstMessageId, 'spam', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertCreated()
        ->assertJsonPath('data.message_id', $firstMessageId)
        ->assertJsonPath('data.flagger.id', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertJsonPath('data.reason', 'spam')
        ->assertJsonPath('data.resolved_at', null);

    expect(ForumFlag::query()->count())->toBe(1);

    $flag = ForumFlag::query()->first();
    expect((string) $flag->message_id)->toBe($firstMessageId)
        ->and((string) $flag->flagger_member_id)->toBe('717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->and($flag->reason)->toBe('spam')
        ->and($flag->resolved_at)->toBeNull();
});

it('404s a flag from a non-member of the topic channel, like an unknown post', function (): void {
    [, $firstMessageId] = openModTopic();

    flagPost($firstMessageId, 'spam', 'bed945e0-718a-8762-91b2-2dd13f70586a')->assertStatus(404)->assertJsonPath('code', 'message_not_found');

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

    seatMember($channelId, '717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    flagPost($firstMessageId, '', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertStatus(422)
        ->assertJsonFragment(['pointer' => '#/reason']);

    expect(ForumFlag::query()->count())->toBe(0);
});

it('treats a second flag by the same member as an idempotent refresh of the one row', function (): void {
    [$channelId, $firstMessageId] = openModTopic();

    seatMember($channelId, '717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    $first = flagPost($firstMessageId, 'spam', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertCreated();
    $flagId = (string) $first->json('data.id');

    expect(ForumFlag::query()->count())->toBe(1);

    // A second flag by the SAME reporter updates the same row (new reason), never a
    // second report — the once-per-user unique (message_id, flagger_member_id).
    $second = flagPost($firstMessageId, 'now it is abuse', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertCreated();

    expect(ForumFlag::query()->count())->toBe(1)
        ->and((string) $second->json('data.id'))->toBe($flagId);

    $flag = ForumFlag::query()->firstOrFail();
    expect($flag->reason)->toBe('now it is abuse');
});

it('re-opens a resolved flag when the same member re-flags the post', function (): void {
    [$channelId, $firstMessageId] = openModTopic();

    seatMember($channelId, '717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    $first = flagPost($firstMessageId, 'spam', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertCreated();
    $flagId = (string) $first->json('data.id');

    // Owner resolves the flag directly.
    resolveFlag($flagId, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertNoContent();
    expect(ForumFlag::query()->findOrFail($flagId)->resolved_at)->not->toBeNull();

    // The same member re-flags — the once-per-user row re-opens (resolved_at cleared).
    flagPost($firstMessageId, 'still spam', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertCreated();

    expect(ForumFlag::query()->count())->toBe(1)
        ->and(ForumFlag::query()->findOrFail($flagId)->resolved_at)->toBeNull();
});

it('two distinct members flagging the same post record two separate rows', function (): void {
    [$channelId, $firstMessageId] = openModTopic();

    seatMember($channelId, '717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    seatMember($channelId, 'dc8f4435-2c64-e562-95f3-3e636b555252');

    flagPost($firstMessageId, 'a', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertCreated();
    flagPost($firstMessageId, 'b', 'dc8f4435-2c64-e562-95f3-3e636b555252')->assertCreated();

    // The once-per-user rule is per reporter — two reporters, two open flags.
    expect(ForumFlag::query()->where('message_id', $firstMessageId)->count())->toBe(2);
});

it('422s flagging a message that does not belong to a forum topic', function (): void {
    // A forum-space post on a forum-space channel that is NOT registered as a forum
    // TOPIC (no forum_topics row). The controller resolves it fine on the forum space
    // (so it is not a 404), the flagger is a seated member (so it is not a 403), but the
    // Action's belonging guard (findByChannelId returns null) rejects it with a 422.
    $channel = ForumChannel::query()->create([
        'type' => 'forum_topic',
        'created_by_type' => 'user', 'created_by_id' => '25f2b827-1f7f-fa7e-5a33-96421f54155f',
    ]);

    $message = ForumMessage::query()->create([
        'channel_id' => $channel->getKey(),
        'position' => 1,
        'position_source' => 'backfill',
        'revision' => 1,
        'sender_type' => 'user', 'sender_id' => '25f2b827-1f7f-fa7e-5a33-96421f54155f',
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
    ]);

    seatMember((string) $channel->getKey(), '717982dd-6ff5-72fd-8e4c-2d9ceb205148', MemberRole::Member);

    flagPost((string) $message->getKey(), 'spam', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertStatus(422)
        ->assertJsonFragment(['pointer' => '#/message_id']);

    expect(ForumFlag::query()->count())->toBe(0);
});

it('404s a flag on a wholly unknown message', function (): void {
    flagPost('478a8386-de95-2e6b-726d-6b893744e983', 'spam', '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertStatus(404);
});

// ===========================================================================
// AC2 — HIDE (moderator)
// ===========================================================================

it('hides a post as a moderator: status Hidden, audit row, open flags resolved', function (): void {
    [$channelId, $firstMessageId] = openModTopic();

    // A member flags the first post; then the owner (moderator) hides it.
    seatMember($channelId, '717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $flagResponse = flagPost($firstMessageId, 'spam', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertCreated();
    $flagId = (string) $flagResponse->json('data.id');

    hidePost($firstMessageId, '25f2b827-1f7f-fa7e-5a33-96421f54155f', ['reason_code' => 'abuse', 'note' => 'gone'])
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
        ->and((string) $row->actor_id)->toBe('25f2b827-1f7f-fa7e-5a33-96421f54155f')
        ->and($row->reason_code)->toBe('abuse')
        ->and($row->note)->toBe('gone');

    // The open flag on the post was resolved as a side effect of the hide.
    expect(ForumFlag::query()->findOrFail($flagId)->resolved_at)->not->toBeNull();
});

it('403s a hide from a member without the DeleteAnyMessage grant', function (): void {
    [$channelId, $firstMessageId] = openModTopic();

    // A plain Member lacks DeleteAnyMessage in the forum_topic matrix.
    seatMember($channelId, '717982dd-6ff5-72fd-8e4c-2d9ceb205148', MemberRole::Member);

    hidePost($firstMessageId, '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertStatus(403);

    // Nothing changed: still Sent, no audit row.
    expect(ForumMessage::query()->findOrFail($firstMessageId)->status)->toBe(MessageStatus::Sent)
        ->and(ForumModerationAction::query()->count())->toBe(0);
});

it('404s a hide from a non-member, like an unknown post', function (): void {
    [, $firstMessageId] = openModTopic();

    hidePost($firstMessageId, 'bed945e0-718a-8762-91b2-2dd13f70586a')->assertStatus(404)->assertJsonPath('code', 'message_not_found');

    expect(ForumMessage::query()->findOrFail($firstMessageId)->status)->toBe(MessageStatus::Sent);
});

it('allows a seated Moderator (holding DeleteAnyMessage) to hide a post', function (): void {
    [$channelId, $firstMessageId] = openModTopic();

    seatMember($channelId, 'd9f32dfe-9070-19c5-878e-32ec0319f32c', MemberRole::Moderator);

    hidePost($firstMessageId, 'd9f32dfe-9070-19c5-878e-32ec0319f32c')
        ->assertOk()
        ->assertJsonPath('data.status', MessageStatus::Hidden->value);

    expect(ForumMessage::query()->findOrFail($firstMessageId)->status)->toBe(MessageStatus::Hidden);
});

it('422s re-hiding an already-hidden post', function (): void {
    [, $firstMessageId] = openModTopic();

    hidePost($firstMessageId, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    hidePost($firstMessageId, '25f2b827-1f7f-fa7e-5a33-96421f54155f')
        ->assertStatus(422)
        ->assertJsonFragment(['pointer' => '#/message_id']);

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

    hidePost($firstMessageId, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();
    expect(ForumMessage::query()->findOrFail($firstMessageId)->status)->toBe(MessageStatus::Hidden);

    restorePost($firstMessageId, '25f2b827-1f7f-fa7e-5a33-96421f54155f')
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
        ->and((string) $row->actor_id)->toBe('25f2b827-1f7f-fa7e-5a33-96421f54155f');
});

it('rejects a stale restore revision without changing the post or its audit trail', function (): void {
    [, $firstMessageId] = openModTopic();

    hidePost($firstMessageId, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    restorePost($firstMessageId, '25f2b827-1f7f-fa7e-5a33-96421f54155f', revision: 1)
        ->assertStatus(412);

    expect(ForumMessage::query()->findOrFail($firstMessageId)->status)->toBe(MessageStatus::Hidden)
        ->and(ForumModerationAction::query()->where('action', ForumModerationAction::ACTION_RESTORE)->count())->toBe(0);
});

it('422s restoring a post that is not hidden', function (): void {
    [, $firstMessageId] = openModTopic();

    restorePost($firstMessageId, '25f2b827-1f7f-fa7e-5a33-96421f54155f')
        ->assertStatus(422)
        ->assertJsonFragment(['pointer' => '#/message_id']);

    expect(ForumModerationAction::query()
        ->where('action', ForumModerationAction::ACTION_RESTORE)
        ->count())->toBe(0);
});

it('404s a restore from a member without the DeleteAnyMessage grant, who cannot see the hidden post', function (): void {
    [$channelId, $firstMessageId] = openModTopic();

    hidePost($firstMessageId, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    seatMember($channelId, '717982dd-6ff5-72fd-8e4c-2d9ceb205148', MemberRole::Member);

    restorePost($firstMessageId, '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertNotFound()
        ->assertJson(['code' => 'message_not_found']);

    // Still hidden — the denied restore changed nothing.
    expect(ForumMessage::query()->findOrFail($firstMessageId)->status)->toBe(MessageStatus::Hidden);
});

// ===========================================================================
// AC4 — VISIBILITY on the topic read path
// ===========================================================================

it('excludes a hidden post from a non-moderator page but includes it for a moderator', function (): void {
    [$channelId, $firstMessageId, $slug] = openModTopic();

    $reply = postModReply($channelId, 'second post', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    // Seat a plain member (non-moderator viewer).
    seatMember($channelId, '717982dd-6ff5-72fd-8e4c-2d9ceb205148', MemberRole::Member);

    hidePost($firstMessageId, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    // Non-moderator viewer: the hidden post is gone, the visible one stays.
    $memberIds = collect(
        flagQueueViewerPosts($slug, '717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->all();

    expect($memberIds)->toContain($reply)
        ->and($memberIds)->not->toContain($firstMessageId);

    // Moderator viewer: the hidden post is present alongside the visible one.
    $ownerIds = collect(
        flagQueueViewerPosts($slug, '25f2b827-1f7f-fa7e-5a33-96421f54155f'),
    )->all();

    expect($ownerIds)->toContain($reply)
        ->and($ownerIds)->toContain($firstMessageId);
});

it('keeps cursor pagination stable across a now-hidden post for a non-moderator', function (): void {
    [$channelId, $firstMessageId, $slug] = openModTopic();

    // A seated, non-moderator viewer (plain member: view yes, moderate no).
    seatMember($channelId, 'ba5041c3-9574-45fa-ac88-261a76de4983', MemberRole::Member);

    // Build a deterministic newest-first sequence: p1(first), p2, p3, p4.
    $p2 = postModReply($channelId, 'post 2', '25f2b827-1f7f-fa7e-5a33-96421f54155f');
    $p3 = postModReply($channelId, 'post 3', '25f2b827-1f7f-fa7e-5a33-96421f54155f');
    $p4 = postModReply($channelId, 'post 4', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    // Hide a MIDDLE post (p3) so the visible set is [p4, p2, p1] newest-first.
    hidePost($p3, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    // Page the non-moderator viewer 2 at a time and walk the cursor to exhaustion.
    $seen = [];
    $cursor = null;

    do {
        $params = ['slug' => $slug, 'limit' => 2];

        if ($cursor !== null) {
            $params['cursor'] = $cursor;
        }

        $page = test()->getJson(modUrl('topics.show', $params), modHeaders('ba5041c3-9574-45fa-ac88-261a76de4983'))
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

    $reply = postModReply($channelId, 'second post', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    seatMember($channelId, '717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    seatMember($channelId, 'dc8f4435-2c64-e562-95f3-3e636b555252');

    $openFlag = flagPost($firstMessageId, 'spam', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertCreated();
    $toResolve = flagPost($reply, 'noise', 'dc8f4435-2c64-e562-95f3-3e636b555252')->assertCreated();

    // Resolve one flag directly — it must drop out of the queue.
    resolveFlag((string) $toResolve->json('data.id'), '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertNoContent();

    $queue = flagQueue($slug, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    $ids = collect($queue->json('data'))->pluck('id')->map(fn ($v) => (string) $v)->all();

    expect($ids)->toContain((string) $openFlag->json('data.id'))
        ->and($ids)->not->toContain((string) $toResolve->json('data.id'));
});

it('403s the flag queue for a non-moderator member', function (): void {
    [$channelId, , $slug] = openModTopic();

    seatMember($channelId, '717982dd-6ff5-72fd-8e4c-2d9ceb205148', MemberRole::Member);

    flagQueue($slug, '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertStatus(403);
});

it('404s the flag queue for a non-member, like an unknown topic', function (): void {
    [, , $slug] = openModTopic();

    flagQueue($slug, 'bed945e0-718a-8762-91b2-2dd13f70586a')->assertStatus(404)->assertJsonPath('code', 'channel_not_found');
});

it('resolves a single open flag as a moderator', function (): void {
    [$channelId, $firstMessageId] = openModTopic();

    seatMember($channelId, '717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $flag = flagPost($firstMessageId, 'spam', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertCreated();
    $flagId = (string) $flag->json('data.id');

    resolveFlag($flagId, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertNoContent();

    $resolved = ForumFlag::query()->findOrFail($flagId);
    expect($resolved->resolved_at)->not->toBeNull()
        ->and((string) $resolved->resolved_by_member_id)->toBe('25f2b827-1f7f-fa7e-5a33-96421f54155f');

    // A resolve_flag audit row was appended (no status transition).
    expect(ForumModerationAction::query()
        ->where('message_id', $firstMessageId)
        ->where('action', ForumModerationAction::ACTION_RESOLVE_FLAG)
        ->count())->toBe(1);
});

it('rejects unknown fields before resolving a flag', function (): void {
    [$channelId, $messageId] = openModTopic();
    seatMember($channelId, '717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $flagId = flagPost($messageId, 'spam', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertCreated()->json('data.id');

    $this->postJson(modUrl('flags.resolve', ['id' => $flagId]), ['bogus' => true], modHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))
        ->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed');

    expect(ForumFlag::query()->findOrFail($flagId)->resolved_at)->toBeNull();
});

it('resolves a topic subscription target only by its canonical channel key', function (): void {
    [$channelId] = openModTopic();
    $topics = app(ForumTopicReadRepository::class);

    expect($topics->findByChannelId($channelId)?->getKey())->toBe($channelId)
        ->and($topics->findByChannelId(strtoupper($channelId)))->toBeNull()
        ->and($topics->findByChannelId('not-a-key'))->toBeNull();
});

it('403s resolving a flag as a non-moderator member', function (): void {
    [$channelId, $firstMessageId] = openModTopic();

    seatMember($channelId, '717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $flag = flagPost($firstMessageId, 'spam', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertCreated();
    $flagId = (string) $flag->json('data.id');

    resolveFlag($flagId, '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertStatus(403);

    expect(ForumFlag::query()->findOrFail($flagId)->resolved_at)->toBeNull();
});

it('422s resolving an already-resolved flag', function (): void {
    [$channelId, $firstMessageId] = openModTopic();

    seatMember($channelId, '717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $flag = flagPost($firstMessageId, 'spam', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertCreated();
    $flagId = (string) $flag->json('data.id');

    resolveFlag($flagId, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertNoContent();

    resolveFlag($flagId, '25f2b827-1f7f-fa7e-5a33-96421f54155f')
        ->assertStatus(422)
        ->assertJsonFragment(['pointer' => '#/flag']);
});

it('does not resurface a flag auto-resolved by a hide', function (): void {
    [$channelId, $firstMessageId, $slug] = openModTopic();

    seatMember($channelId, '717982dd-6ff5-72fd-8e4c-2d9ceb205148', MemberRole::Member);
    $flag = flagPost($firstMessageId, 'spam', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertCreated();
    $flagId = (string) $flag->json('data.id');

    // The queue shows the open flag before the hide.
    $before = collect(flagQueue($slug, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk()->json('data'))
        ->pluck('id')->map(fn ($v) => (string) $v)->all();
    expect($before)->toContain($flagId);

    // Hiding the post auto-resolves its open flags...
    hidePost($firstMessageId, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    // ...so the queue no longer lists it, and it stays gone.
    $after = collect(flagQueue($slug, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk()->json('data'))
        ->pluck('id')->map(fn ($v) => (string) $v)->all();

    expect($after)->not->toContain($flagId)
        ->and(ForumFlag::query()->findOrFail($flagId)->resolved_at)->not->toBeNull();

    // Restoring the post does NOT re-open the resolved flag.
    restorePost($firstMessageId, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk();

    $afterRestore = collect(flagQueue($slug, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk()->json('data'))
        ->pluck('id')->map(fn ($v) => (string) $v)->all();

    expect($afterRestore)->not->toContain($flagId);
});

// ===========================================================================
// AC5 — FLAG QUEUE — regression: flags on OLDER posts (page 2+) must surface
// ===========================================================================

// Regression guard for commit 5898c3d. The per-topic flag queue used to be built from
// the FIRST PAGE of the topic's post ids (chatom.messages()->history(limit)), so a flag
// on an OLDER post — one that falls off that newest-first first page — was silently
// MISSED. The fix scopes the queue by CHANNEL (JOIN forum_flags -> forum space messages
// on channel_id), so an older post's flag surfaces regardless of how many posts precede
// it. These tests pin exactly that.
//
// Kept cheap and deterministic: instead of posting 50+ posts to overflow the 50-post
// default page, the queue is hit with a SMALL ?limit. Under the OLD code that same
// ?limit also bounded the post-history first page, so the oldest post fell off it — the
// bug reproduces with only a handful of posts.

it('surfaces a flag on the OLDEST post even when it falls off the post-history first page', function (): void {
    [$channelId, $firstMessageId, $slug] = openModTopic();

    seatMember($channelId, '717982dd-6ff5-72fd-8e4c-2d9ceb205148', MemberRole::Member);

    // Newest-first post history is [p3, p2, p1(first)]. The first post is the OLDEST.
    postModReply($channelId, 'post 2', '25f2b827-1f7f-fa7e-5a33-96421f54155f');
    postModReply($channelId, 'post 3', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    // Flag ONLY the oldest post — the one the old first-page-only queue would drop when
    // the first page holds fewer posts than the topic has.
    $flag = flagPost($firstMessageId, 'spam', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertCreated();
    $flagId = (string) $flag->json('data.id');

    // Hit the queue with ?limit=1. Under the OLD code this same limit bounded the
    // post-history first page to just the NEWEST post (p3), so the oldest post's flag was
    // never in scope. Under the fix the queue is channel-scoped, so it surfaces.
    $queue = test()->getJson(modUrl('topics.flags', ['slug' => $slug]).'?limit=1', modHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))
        ->assertOk();

    $ids = collect($queue->json('data'))->pluck('id')->map(fn ($v) => (string) $v)->all();

    expect($ids)->toContain($flagId);
});

it('reaches open flags on posts across queue pages via the cursor (older posts included)', function (): void {
    [$channelId, $firstMessageId, $slug] = openModTopic();

    seatMember($channelId, '717982dd-6ff5-72fd-8e4c-2d9ceb205148', MemberRole::Member);

    // Three posts, oldest-first p1(first), p2, p3. Flag EVERY post so there is an open
    // flag on the oldest (p1) as well as the newer ones.
    $p2 = postModReply($channelId, 'post 2', '25f2b827-1f7f-fa7e-5a33-96421f54155f');
    $p3 = postModReply($channelId, 'post 3', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    // Flag order sets the newest-first queue order by created_at: f(p1) is oldest flag,
    // then f(p2), then f(p3). Each flagPost is a distinct instant (openModTopic/postModReply
    // advance the clock), so the (created_at, id) cursor key is total.
    $fFirst = (string) flagPost($firstMessageId, 'a', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertCreated()->json('data.id');
    Carbon::setTestNow(now()->addSeconds(10));
    $fP2 = (string) flagPost($p2, 'b', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertCreated()->json('data.id');
    Carbon::setTestNow(now()->addSeconds(10));
    $fP3 = (string) flagPost($p3, 'c', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertCreated()->json('data.id');

    // Walk the queue one flag per page to exhaustion — every open flag, on new AND old
    // posts, must be reachable through the cursor with no skips and no duplicates.
    $seen = [];
    $cursor = null;

    do {
        $url = modUrl('topics.flags', ['slug' => $slug]).'?limit=1';

        if ($cursor !== null) {
            $url .= '&cursor='.$cursor;
        }

        $page = test()->getJson($url, modHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))->assertOk();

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

    seatMember($channelId, '717982dd-6ff5-72fd-8e4c-2d9ceb205148', MemberRole::Member);

    $p2 = postModReply($channelId, 'post 2', '25f2b827-1f7f-fa7e-5a33-96421f54155f');
    $p3 = postModReply($channelId, 'post 3', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    $fFirst = (string) flagPost($firstMessageId, 'a', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertCreated()->json('data.id');
    Carbon::setTestNow(now()->addSeconds(10));
    $fP2 = (string) flagPost($p2, 'b', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertCreated()->json('data.id');
    Carbon::setTestNow(now()->addSeconds(10));
    $fP3 = (string) flagPost($p3, 'c', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertCreated()->json('data.id');

    // Resolve the NEWEST flag (on p3) — it must drop out of the paged queue, while the
    // older open flags (including the oldest post's) stay reachable across pages.
    resolveFlag($fP3, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertNoContent();

    $seen = [];
    $cursor = null;

    do {
        $url = modUrl('topics.flags', ['slug' => $slug]).'?limit=1';

        if ($cursor !== null) {
            $url .= '&cursor='.$cursor;
        }

        $page = test()->getJson($url, modHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'))->assertOk();

        foreach ((array) $page->json('data') as $row) {
            $seen[] = (string) $row['id'];
        }

        $cursor = $page->json('meta.next_cursor');
    } while ($cursor !== null);

    expect($seen)->toBe([$fP2, $fFirst])
        ->and($seen)->not->toContain($fP3)
        ->and($seen)->toContain($fFirst);
});

it('records a privacy-safe A24 moderate row without the hide note', function (): void {
    [, $firstMessageId] = openModTopic();

    hidePost($firstMessageId, '25f2b827-1f7f-fa7e-5a33-96421f54155f', [
        'reason_code' => 'abuse',
        'note' => 'gone-private-note',
    ])->assertOk();

    $rows = DB::table('chatom_audit_records')->get();

    expect($rows)->toHaveCount(1)
        ->and($rows[0]->action)->toBe(AuditAction::Moderate->value);

    $target = is_string($rows[0]->target)
        ? json_decode($rows[0]->target, true, 512, JSON_THROW_ON_ERROR)
        : (array) $rows[0]->target;

    expect($target['action'])->toBe('hide')
        ->and($target['reason_code'])->toBe('abuse')
        ->and($target['message_id'])->toBe($firstMessageId)
        ->and(json_encode($rows[0]))->not->toContain('gone-private-note');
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

// ---------------------------------------------------------------------------
// The topic payload does not name a withheld post (review r5 #1)
// ---------------------------------------------------------------------------

function topicPointers(string $slug, string|int $actorId): array
{
    $topic = test()->getJson(modUrl('topics.show', ['slug' => $slug]), modHeaders($actorId))->assertOk()->json('data');

    return array_intersect_key($topic, array_flip(['first_message_id', 'accepted_message_id', 'accepted_at', 'accepted_by']));
}

it('nulls the first and accepted post pointers of a hidden post for a non-moderator, keeps them for a moderator and after a restore', function (): void {
    $owner = '25f2b827-1f7f-fa7e-5a33-96421f54155f';
    $member = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    [$channelId, $firstMessageId, $slug] = openModTopic();
    $reply = postModReply($channelId, 'the answer', $owner);
    seatMember($channelId, $member);

    test()->postJson(modUrl('topics.accept', ['slug' => $slug]), ['message_id' => $reply], modHeaders($owner))->assertOk();

    expect(topicPointers($slug, $member))->toMatchArray(['first_message_id' => $firstMessageId, 'accepted_message_id' => $reply]);

    hidePost($reply, $owner)->assertOk();
    hidePost($firstMessageId, $owner)->assertOk();

    expect(topicPointers($slug, $member))->toBe(['first_message_id' => null, 'accepted_message_id' => null, 'accepted_at' => null, 'accepted_by' => null])
        ->and(topicPointers($slug, $owner))->toMatchArray(['first_message_id' => $firstMessageId, 'accepted_message_id' => $reply])
        ->and(topicPointers($slug, $owner)['accepted_by'])->not->toBeNull();

    // The list route masks the same way.
    $row = collect(test()->getJson(modUrl('topics.index'), modHeaders($member))->assertOk()->json('data'))->firstWhere('slug', $slug);
    expect($row['first_message_id'])->toBeNull()->and($row['accepted_message_id'])->toBeNull();

    restorePost($reply, $owner)->assertOk();
    restorePost($firstMessageId, $owner)->assertOk();

    expect(topicPointers($slug, $member))->toMatchArray(['first_message_id' => $firstMessageId, 'accepted_message_id' => $reply]);
});

it('nulls the pointers of a pending post for a non-moderator and of a deleted post for everyone', function (): void {
    $owner = '25f2b827-1f7f-fa7e-5a33-96421f54155f';
    $member = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    [$channelId, $firstMessageId, $slug] = openModTopic();
    $reply = postModReply($channelId, 'the answer', $owner);
    seatMember($channelId, $member);

    test()->postJson(modUrl('topics.accept', ['slug' => $slug]), ['message_id' => $reply], modHeaders($owner))->assertOk();

    ForumMessage::query()->whereKey($reply)->update(['status' => MessageStatus::Pending->value]);

    expect(topicPointers($slug, $member)['accepted_message_id'])->toBeNull()
        ->and(topicPointers($slug, $owner)['accepted_message_id'])->toBe($reply);

    ForumMessage::query()->whereKey($reply)->update(['status' => MessageStatus::Sent->value, 'deleted_at' => now()]);

    expect(topicPointers($slug, $member)['accepted_message_id'])->toBeNull()
        ->and(topicPointers($slug, $owner)['accepted_message_id'])->toBeNull()
        ->and(topicPointers($slug, $owner)['first_message_id'])->toBe($firstMessageId);
});
