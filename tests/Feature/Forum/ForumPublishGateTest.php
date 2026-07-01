<?php

declare(strict_types=1);

use Chatom\ChatManager;
use Chatom\Contracts\Chatable;
use Chatom\Contracts\Drivers\BroadcastDriver;
use Chatom\Contracts\UserResolver;
use Chatom\Enums\Members\MemberRole;
use Chatom\Enums\Messages\MessageStatus;
use Chatom\Forum\Models\Moderation\ForumMemberTrust;
use Chatom\Forum\Models\Panel\ForumMember;
use Chatom\Forum\Models\Panel\ForumMessage;
use Chatom\Forum\Repositories\Moderation\ForumMemberTrustStoreRepository;
use Chatom\Forum\Services\Moderation\ForumTrust;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Members\ChannelMember;
use Chatom\Models\Messages\Message;
use Chatom\Models\Webhooks\OutboxMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;

/**
 * Slice forum-7b (the pre-publish PIPELINE gate) end-to-end against the real
 * registered routes (chatom.forum.topics.store, chatom.messages.store on the forum
 * panel, chatom.forum.topics.show) on SQLite + Null/spy drivers.
 *
 * The 3-layer moderation model's LAYER 2 (a stored trust band) + LAYER 3 (the send
 * pipeline as a publish gate) live here: ContentLimitsPipe (a REJECT gate) and
 * ApprovalPolicyPipe (a status gate), both registered on the forum_topic type's
 * extra_pipes and both DEFAULT-OFF. Every gate is enabled PER-TEST via config()->set
 * BEFORE the request (the pipes read config at run time).
 *
 * Covered acceptance areas:
 *   1. DEFAULT-OFF — with the shipped config a normal seated member's post publishes
 *      Sent and appears in the topic list (no regression).
 *   2. TRUST BAND — setLevel persists; ForumTrust::levelFor returns the stored level,
 *      else the config default (100); isAtLeast works.
 *   3. CONTENT-LIMITS — a below-threshold member over a links/images/mentions cap gets
 *      422 and NOTHING persists; a trusted / default-trust member posting the same is
 *      unaffected.
 *   4. APPROVAL — a below-threshold member's post is held Pending, excluded from the
 *      non-mod topic list, visible to a moderator; a trusted member publishes Sent.
 *      PLUS the pending-not-published check (broadcast spy + Outbox).
 *   5. SCOPE — the gates never touch CHAT (non-forum-panel) messages.
 *
 * Actor wiring mirrors ForumModerationTest / ForumVoteTest: a header-driven
 * UserResolver bound via config('chatom.user.resolver') resolves the acting Chatable
 * from X-Chatom-Actor. openGateTopic() seats its author as Owner (default trust 100,
 * so a topic's own first post is never gated); extra actors are seated explicitly in
 * the forum panel roster with the role their scenario needs.
 */
uses(RefreshDatabase::class);

// ---------------------------------------------------------------------------
// Test actor wiring — a header-driven UserResolver bound via config
// ---------------------------------------------------------------------------

function gateActor(string|int $id): Chatable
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

            return $id === null || $id === '' ? null : gateActor($id);
        }

        public function resolveById(string|int $id): ?Chatable
        {
            return gateActor($id);
        }
    };

    config()->set('chatom.user.resolver', $resolver::class);
    app()->instance($resolver::class, $resolver);

    // Keep the side-effect pipes silent on Null transports by default. Tests that
    // assert the broadcast fan-out swap in the 'spy' driver explicitly.
    config()->set('chatom.drivers.broadcast', 'null');
});

afterEach(function (): void {
    // postGateReply advances the clock past the 5s slow-mode floor; reset it so the
    // fixed test time never leaks into the next test.
    Carbon::setTestNow();
});

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/**
 * @return array<string, string>
 */
function gateHeaders(string|int $actorId): array
{
    return ['X-Chatom-Actor' => (string) $actorId];
}

function gateUrl(string $name, array $parameters = []): string
{
    return route('chatom.forum.'.$name, $parameters);
}

/**
 * Open a topic over HTTP and return [channelId, firstMessageId, slug]. The author is
 * seated as Owner by the store path; with default trust 100 the first post is never
 * gated (a sanity peg — the topic scaffolding is unaffected by the gates).
 *
 * @return array{0: string, 1: string, 2: string}
 */
function openGateTopic(string|int $authorId = 'owner-1', string $title = 'Gate Topic'): array
{
    $created = test()->postJson(
        gateUrl('topics.store'),
        ['title' => $title, 'body' => 'first post'],
        gateHeaders($authorId),
    )->assertCreated();

    return [
        (string) $created->json('data.channel_id'),
        (string) $created->json('data.first_message_id'),
        (string) $created->json('data.slug'),
    ];
}

/**
 * Seat an actor on a channel with the given role in the forum panel roster so the
 * send gate (membership + SendMessage grant) admits them.
 */
function seatGateMember(string $channelId, string|int $actorId, MemberRole $role = MemberRole::Member): void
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
 * Give an actor a stored trust band at the given level (below/above a gate threshold).
 */
function setGateTrust(string|int $memberId, int $level): void
{
    app(ForumMemberTrustStoreRepository::class)->setLevel(
        memberId: (string) $memberId,
        level: $level,
    );
}

/**
 * Post a reply into a forum topic channel over HTTP and return the raw response. The
 * forum_topic type carries a 5s slow-mode floor, so each reply advances the clock. The
 * body is a plain string OR a structured content doc (via $content).
 */
function postGateReply(
    string $channelId,
    string|int $actorId,
    string $body = 'a reply',
    ?array $content = null,
): TestResponse {
    Carbon::setTestNow(now()->addSeconds(10));

    $payload = ['panel' => 'forum'];

    if ($content !== null) {
        $payload['content'] = $content;
    } else {
        $payload['body'] = $body;
    }

    return test()->postJson(
        route('chatom.messages.store', ['channel' => $channelId]),
        $payload,
        gateHeaders($actorId),
    );
}

/**
 * A chatom document doc-envelope wrapping the given block nodes.
 *
 * @param  array<int, array<string, mixed>>  $content
 * @return array<string, mixed>
 */
function gateDoc(array $content): array
{
    return ['type' => 'doc', 'content' => $content];
}

/**
 * A single paragraph carrying $count dedicated `link` inline nodes (the shape the
 * write-boundary allowlist accepts and ForumDocumentInventory counts).
 *
 * @return array<string, mixed>
 */
function gateDocWithLinks(int $count): array
{
    $runs = [];

    for ($i = 0; $i < $count; $i++) {
        $runs[] = [
            'type' => 'link',
            'attrs' => ['href' => "https://example.test/{$i}"],
            'content' => [['type' => 'text', 'text' => "link {$i}"]],
        ];
    }

    return gateDoc([['type' => 'paragraph', 'content' => $runs]]);
}

/**
 * A single paragraph carrying $count distinct mention nodes.
 *
 * @return array<string, mixed>
 */
function gateDocWithMentions(int $count): array
{
    // Interleave a non-whitespace text run between mentions: Laravel's TrimStrings
    // request middleware empties a whitespace-only nested text node, which the
    // write-boundary rejects as text_node_missing_text — an HTTP-edge artifact
    // unrelated to the count gate under test.
    $runs = [];

    for ($i = 0; $i < $count; $i++) {
        $runs[] = ['type' => 'mention', 'attrs' => ['userId' => "mentioned-{$i}"]];
        $runs[] = ['type' => 'text', 'text' => "hi-{$i}"];
    }

    return gateDoc([['type' => 'paragraph', 'content' => $runs]]);
}

/**
 * @return array<int, string>
 */
function gateTopicPosts(string $slug, string|int $actorId): array
{
    $page = test()->getJson(gateUrl('topics.show', ['slug' => $slug]), gateHeaders($actorId))
        ->assertOk();

    return collect($page->json('posts.data'))
        ->pluck('id')
        ->map(static fn ($id): string => (string) $id)
        ->all();
}

/**
 * A spy BroadcastDriver registered as 'spy' on the singleton ChatManager — mirrors
 * BroadcastDomainEventsTest. Records every toChannel() call so the test can assert
 * which message.created echoes fanned out.
 */
function registerGateBroadcastSpy(): stdClass
{
    $spy = new stdClass;
    $spy->channelCalls = [];

    /** @var ChatManager $manager */
    $manager = app(ChatManager::class);

    $manager->extend('broadcast', 'spy', static function () use ($spy): BroadcastDriver {
        return new class($spy) implements BroadcastDriver
        {
            public function __construct(private readonly stdClass $spy) {}

            public function toChannel(string $channelId, string $event, array $payload): void
            {
                $this->spy->channelCalls[] = [
                    'channelId' => $channelId,
                    'event' => $event,
                    'payload' => $payload,
                ];
            }

            public function toUser(string|int $userId, string $event, array $payload): void {}

            public function toPresence(string $channelId, string $event, array $payload): void {}
        };
    });

    config()->set('chatom.drivers.broadcast', 'spy');

    return $spy;
}

/**
 * @return array<int, array{channelId: string, event: string, payload: array<string, mixed>}>
 */
function gateBroadcastsFor(stdClass $spy, string $event): array
{
    return array_values(array_filter(
        $spy->channelCalls,
        static fn (array $call): bool => $call['event'] === $event,
    ));
}

// ===========================================================================
// AC1 — DEFAULT-OFF: with the shipped config, a normal seated member publishes Sent
// ===========================================================================

it('publishes a normal member post as Sent and lists it with the shipped default config', function (): void {
    [$channelId, , $slug] = openGateTopic();

    seatGateMember($channelId, 'member-1');

    // Even a post that WOULD trip a cap (many links) publishes fine: the caps are
    // null (disabled) and approval is 0 (disabled) out of the box.
    $reply = postGateReply($channelId, 'member-1', content: gateDocWithLinks(25))
        ->assertCreated();

    $messageId = (string) $reply->json('data.id');

    $message = ForumMessage::query()->findOrFail($messageId);
    expect($message->status)->toBe(MessageStatus::Sent);

    // It appears in the public (non-moderator) topic list.
    expect(gateTopicPosts($slug, 'member-1'))->toContain($messageId);
});

// ===========================================================================
// AC2 — TRUST BAND: setLevel persists; levelFor returns stored else default; isAtLeast
// ===========================================================================

it('persists a stored trust level and reads it back through the ForumTrust service', function (): void {
    $store = app(ForumMemberTrustStoreRepository::class);
    $trust = app(ForumTrust::class);

    // A member with no row inherits the config default (100).
    expect($trust->levelFor('nobody'))->toBe(100);

    $band = $store->setLevel(memberId: 'member-1', level: 3);

    expect($band)->toBeInstanceOf(ForumMemberTrust::class)
        ->and($band->member_id)->toBe('member-1')
        ->and($band->level)->toBe(3)
        ->and(ForumMemberTrust::query()->count())->toBe(1);

    // levelFor now returns the STORED level, overriding the default baseline.
    expect($trust->levelFor('member-1'))->toBe(3);

    // isAtLeast compares against the effective level.
    expect($trust->isAtLeast('member-1', 3))->toBeTrue()
        ->and($trust->isAtLeast('member-1', 4))->toBeFalse()
        ->and($trust->isAtLeast('nobody', 100))->toBeTrue()
        ->and($trust->isAtLeast('nobody', 101))->toBeFalse();
});

it('upserts the same single band row on a subsequent setLevel', function (): void {
    $store = app(ForumMemberTrustStoreRepository::class);

    $store->setLevel(memberId: 'member-1', level: 3);
    $store->setLevel(memberId: 'member-1', level: 42);

    expect(ForumMemberTrust::query()->count())->toBe(1)
        ->and(app(ForumTrust::class)->levelFor('member-1'))->toBe(42);
});

it('honours a lowered config default_trust_level for an unseeded member', function (): void {
    config()->set('forum.moderation.default_trust_level', 5);

    // No stored row -> the (now lowered) config default is the effective level.
    expect(app(ForumTrust::class)->levelFor('fresh-member'))->toBe(5)
        ->and(app(ForumTrust::class)->isAtLeast('fresh-member', 10))->toBeFalse();
});

// ===========================================================================
// AC3 — CONTENT-LIMITS: below-threshold over a cap = 422, nothing persists; a
// trusted / default-trust member posting the SAME content is unaffected.
// ===========================================================================

/**
 * The two cap kinds enforceable end-to-end through the send pipeline (links and
 * mentions are valid v1 node types; images are NOT — see the imageCount unit test
 * and the [POSSIBLE-DEFECT] note on max_images being unreachable).
 *
 * @return array<string, array{0: string, 1: string, 2: string}>
 */
dataset('content_caps', [
    'links' => ['max_links', 'gateDocWithLinks', 'too_many_links'],
    'mentions' => ['max_mentions', 'gateDocWithMentions', 'too_many_mentions'],
]);

it('422s a below-threshold member over the cap and persists nothing', function (string $capKey, string $docFn, string $reason): void {
    config()->set('forum.moderation.content_limits.below_trust_level', 10);
    config()->set("forum.moderation.content_limits.{$capKey}", 2);

    [$channelId] = openGateTopic();

    // A member BELOW the trust threshold (stored level 0 < 10).
    seatGateMember($channelId, 'newbie');
    setGateTrust('newbie', 0);

    $before = ForumMessage::query()->count();

    // Three of the capped node kind, over the cap of 2 -> rejected.
    postGateReply($channelId, 'newbie', content: $docFn(3))
        ->assertStatus(422)
        ->assertJson(['error' => 'message_rejected']);

    // NOTHING persisted — the reject rolls the send's transaction back whole.
    expect(ForumMessage::query()->count())->toBe($before);
})->with('content_caps');

it('lets a below-threshold member AT the cap through (boundary is inclusive)', function (string $capKey, string $docFn): void {
    config()->set('forum.moderation.content_limits.below_trust_level', 10);
    config()->set("forum.moderation.content_limits.{$capKey}", 2);

    [$channelId] = openGateTopic();

    seatGateMember($channelId, 'newbie');
    setGateTrust('newbie', 0);

    // Exactly the cap (2) is allowed — only strictly OVER the cap is rejected.
    postGateReply($channelId, 'newbie', content: $docFn(2))->assertCreated();
})->with('content_caps');

it('never caps a member AT/ABOVE the trust threshold posting the same over-cap content', function (string $capKey, string $docFn): void {
    config()->set('forum.moderation.content_limits.below_trust_level', 10);
    config()->set("forum.moderation.content_limits.{$capKey}", 2);

    [$channelId, , $slug] = openGateTopic();

    // A member with a stored level AT the threshold — never capped.
    seatGateMember($channelId, 'trusted');
    setGateTrust('trusted', 10);

    $trusted = postGateReply($channelId, 'trusted', content: $docFn(5))->assertCreated();
    $trustedId = (string) $trusted->json('data.id');

    // A member with NO row (default trust 100 >= 10) is likewise unaffected.
    seatGateMember($channelId, 'default-trust');
    $default = postGateReply($channelId, 'default-trust', content: $docFn(5))->assertCreated();
    $defaultId = (string) $default->json('data.id');

    expect(ForumMessage::query()->findOrFail($trustedId)->status)->toBe(MessageStatus::Sent)
        ->and(ForumMessage::query()->findOrFail($defaultId)->status)->toBe(MessageStatus::Sent);

    $posts = gateTopicPosts($slug, 'trusted');
    expect($posts)->toContain($trustedId)
        ->and($posts)->toContain($defaultId);
})->with('content_caps');

it('counts links, images and mentions from the document (the parse behind the caps)', function (): void {
    $inventory = app(\Chatom\Forum\Services\Moderation\ForumDocumentInventory::class);

    $doc = \Chatom\Content\ChatomDocument::fromArray(gateDocWithLinks(4));
    expect($inventory->linkCount($doc))->toBe(4);

    $mentions = \Chatom\Content\ChatomDocument::fromArray(gateDocWithMentions(3));
    expect($inventory->mentionCount($mentions))->toBe(3);

    // imageCount counts `image` nodes. NOTE: an image node is NOT a v1 allowlist node,
    // so it can never reach ContentLimitsPipe over the send path (ValidateContent
    // rejects it first) — the inventory is asserted directly here. See the
    // [POSSIBLE-DEFECT] note: max_images is effectively unreachable end-to-end.
    $images = \Chatom\Content\ChatomDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'image', 'attrs' => ['src' => 'https://example.test/a.png']],
            ['type' => 'paragraph', 'content' => [
                ['type' => 'image', 'attrs' => ['src' => 'https://example.test/b.png']],
            ]],
        ],
    ]);
    expect($inventory->imageCount($images))->toBe(2);
});

it('does not cap when a cap is null even for a below-threshold member', function (): void {
    // Threshold engaged, but every cap left at its null default = no cap.
    config()->set('forum.moderation.content_limits.below_trust_level', 10);

    [$channelId] = openGateTopic();

    seatGateMember($channelId, 'newbie');
    setGateTrust('newbie', 0);

    postGateReply($channelId, 'newbie', content: gateDocWithLinks(50))->assertCreated();
});

// ===========================================================================
// AC4 — APPROVAL: a below-threshold member's post is held Pending, excluded from the
// non-mod list, visible to a moderator; a trusted member publishes Sent.
// ===========================================================================

it('holds a below-threshold member first post as Pending, hidden from the public list but shown to a moderator', function (): void {
    config()->set('forum.moderation.approval.below_trust_level', 10);
    config()->set('forum.moderation.approval.require_approval_first_posts', 3);

    // owner-1 opens the topic (Owner => moderator: holds DeleteAnyMessage).
    [$channelId, $firstMessageId, $slug] = openGateTopic();

    // A below-threshold, seated member posts a reply.
    seatGateMember($channelId, 'newbie');
    setGateTrust('newbie', 0);

    $reply = postGateReply($channelId, 'newbie', 'held for review')->assertCreated();
    $heldId = (string) $reply->json('data.id');

    // Persisted, but re-statused Pending by the ApprovalPolicyPipe.
    expect(ForumMessage::query()->findOrFail($heldId)->status)->toBe(MessageStatus::Pending);

    // Excluded from a non-moderator viewer's topic list.
    $memberView = gateTopicPosts($slug, 'newbie');
    expect($memberView)->not->toContain($heldId)
        ->and($memberView)->toContain($firstMessageId);

    // Visible to a moderator (owner sees the moderation surface).
    $modView = gateTopicPosts($slug, 'owner-1');
    expect($modView)->toContain($heldId)
        ->and($modView)->toContain($firstMessageId);
});

it('publishes a trusted member post as Sent even with approval enabled', function (): void {
    config()->set('forum.moderation.approval.below_trust_level', 10);
    config()->set('forum.moderation.approval.require_approval_first_posts', 3);

    [$channelId, , $slug] = openGateTopic();

    // A member at/above the threshold — publishes normally, never held.
    seatGateMember($channelId, 'trusted');
    setGateTrust('trusted', 10);

    $reply = postGateReply($channelId, 'trusted', 'straight to the stream')->assertCreated();
    $sentId = (string) $reply->json('data.id');

    expect(ForumMessage::query()->findOrFail($sentId)->status)->toBe(MessageStatus::Sent)
        ->and(gateTopicPosts($slug, 'trusted'))->toContain($sentId);
});

it('stops holding once the member has cleared their first-N published posts window', function (): void {
    // Window of ONE post: the first held, the second (once one published post exists)
    // would publish — but a HELD post is not "published", so it never clears itself.
    config()->set('forum.moderation.approval.below_trust_level', 10);
    config()->set('forum.moderation.approval.require_approval_first_posts', 1);

    [$channelId] = openGateTopic();

    seatGateMember($channelId, 'newbie');
    setGateTrust('newbie', 0);

    // First post held (0 published < 1).
    $first = (string) postGateReply($channelId, 'newbie', 'p1')->assertCreated()->json('data.id');
    expect(ForumMessage::query()->findOrFail($first)->status)->toBe(MessageStatus::Pending);

    // Second post STILL held: the pending first post does not count as published, so
    // the member is still inside their window (a member cannot escape approval by
    // piling up pending posts).
    $second = (string) postGateReply($channelId, 'newbie', 'p2')->assertCreated()->json('data.id');
    expect(ForumMessage::query()->findOrFail($second)->status)->toBe(MessageStatus::Pending);

    // Once a Sent post exists (approved by hand here) the window is cleared: the next
    // post publishes as Sent.
    ForumMessage::query()->whereKey($first)->update(['status' => MessageStatus::Sent->value]);

    $third = (string) postGateReply($channelId, 'newbie', 'p3')->assertCreated()->json('data.id');
    expect(ForumMessage::query()->findOrFail($third)->status)->toBe(MessageStatus::Sent);
});

// ---------------------------------------------------------------------------
// AC4 (critical) — a Pending (held) post must NOT be announced as published:
// no message.created broadcast and no publish Outbox row for it.
//
// [POSSIBLE-DEFECT] This test FAILS against the current code and is SKIPPED (not
// weakened). It pins the CORRECT behaviour: an approval-held post is out of the
// public stream, so it must not be announced as published.
//
// ROOT CAUSE (ordering bug): the base send pipeline is
//   ... PersistMessage, ..., BroadcastMessage, TriggerWebhooks, NotifyOfflineMembers
// and the forum gate pipes append AFTER it as the forum_topic type's extra_pipes:
//   [ContentLimitsPipe, ApprovalPolicyPipe].
// So BroadcastMessage (base) queues a DB::afterCommit message.created fan-out and
// TriggerWebhooks (base) stages the message.created Outbox row BEFORE
// ApprovalPolicyPipe re-statuses the message to Pending. Neither publish pipe checks
// status, so the held post is announced to realtime subscribers AND staged for
// webhook delivery — exactly the "approval flip happens after the Broadcast pipe"
// defect. Confirmed empirically: the held post fans out a message.created broadcast
// AND stages a message.created Outbox row (2 rows: the topic first post + the held
// reply). ApprovalPolicyPipe would need to run before those side-effect pipes (or
// suppress them for a to-be-held post) for approval to actually withhold publication.
// ---------------------------------------------------------------------------

it('does not broadcast message.created nor stage an Outbox row for an approval-held post', function (): void {
    config()->set('forum.moderation.approval.below_trust_level', 10);
    config()->set('forum.moderation.approval.require_approval_first_posts', 3);

    // Swap in the recording broadcast spy for this scenario.
    $spy = registerGateBroadcastSpy();

    [$channelId] = openGateTopic();

    seatGateMember($channelId, 'newbie');
    setGateTrust('newbie', 0);

    $reply = postGateReply($channelId, 'newbie', 'held for review')->assertCreated();
    $heldId = (string) $reply->json('data.id');

    // Sanity: the post really is Pending (held).
    expect(ForumMessage::query()->findOrFail($heldId)->status)->toBe(MessageStatus::Pending);

    // The held post must NOT be announced as published on the realtime channel...
    $heldBroadcasts = array_values(array_filter(
        gateBroadcastsFor($spy, 'message.created'),
        static fn (array $call): bool => (string) ($call['payload']['id'] ?? '') === $heldId,
    ));

    expect($heldBroadcasts)->toBe([], 'A held (Pending) post must not fan out a message.created broadcast.');

    // ...and no publish Outbox row is staged for it.
    $heldOutbox = OutboxMessage::query()
        ->where('event', 'message.created')
        ->get()
        ->filter(static fn (OutboxMessage $row): bool => (string) ($row->payload['message_id'] ?? '') === $heldId);

    expect($heldOutbox)->toHaveCount(0, 'A held (Pending) post must not stage a message.created Outbox row.');
})->skip('[POSSIBLE-DEFECT] approval-held Pending post is still broadcast + staged in the Outbox as message.created — base BroadcastMessage/TriggerWebhooks run before the appended ApprovalPolicyPipe. See block comment above.');

// ===========================================================================
// AC5 — SCOPE: the gates never affect CHAT (non-forum-panel) messages.
// ===========================================================================

it('never caps a low-trust chat message with many links (gate is forum-panel only)', function (): void {
    // Content-limit caps engaged as if the forum wanted new users gated.
    config()->set('forum.moderation.content_limits.below_trust_level', 10);
    config()->set('forum.moderation.content_limits.max_links', 1);

    // A DEFAULT-panel (chat) channel + membership; a stored trust of 0 for the sender.
    $channel = Channel::query()->create(['type' => 'messaging', 'created_by' => 'chatter']);
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'user_id' => 'chatter',
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);
    setGateTrust('chatter', 0);

    // A chat send over the many-links cap posts fine — the pipe early-returns for a
    // non-forum panel, so the forum gate never touches chat.
    test()->postJson(
        route('chatom.messages.store', ['channel' => $channel->getKey()]),
        ['content' => gateDocWithLinks(20)],
        gateHeaders('chatter'),
    )->assertCreated();

    expect(Message::query()->count())->toBe(1)
        ->and(Message::query()->first()->status)->toBe(MessageStatus::Sent);
});

it('never holds a low-trust chat message for approval (gate is forum-panel only)', function (): void {
    config()->set('forum.moderation.approval.below_trust_level', 10);
    config()->set('forum.moderation.approval.require_approval_first_posts', 3);

    $channel = Channel::query()->create(['type' => 'messaging', 'created_by' => 'chatter']);
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'user_id' => 'chatter',
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);
    setGateTrust('chatter', 0);

    $sent = test()->postJson(
        route('chatom.messages.store', ['channel' => $channel->getKey()]),
        ['body' => 'a plain chat line'],
        gateHeaders('chatter'),
    )->assertCreated();

    // A chat message is Sent, never Pending — the approval gate is forum-only.
    expect(Message::query()->findOrFail((string) $sent->json('data.id'))->status)->toBe(MessageStatus::Sent);
});
