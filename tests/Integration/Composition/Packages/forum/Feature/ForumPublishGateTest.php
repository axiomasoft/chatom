<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Moderation\Internal\Models\ForumMemberTrust;
use Chatom\Forum\Moderation\Internal\Persistence\ForumMemberTrustStoreRepository;
use Chatom\Forum\Moderation\Internal\Services\ForumDocumentInventory;
use Chatom\Forum\Moderation\Internal\Services\ForumTrust;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Models\Message;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;

/**
 * Slice forum-7b (the pre-publish PIPELINE gate) end-to-end against the real
 * registered routes (chatom.forum.topics.store, chatom.messages.store on the forum
 * space, chatom.forum.topics.show) on SQLite + Null/spy drivers.
 *
 * The moderation model's stored TRUST BAND + the send pipeline's CONTENT-LIMITS
 * REJECT gate (ContentLimitsStage) live here, registered on the forum_topic type's
 * validation stage contribution and DEFAULT-OFF. Each gate is enabled PER-TEST via config()->set BEFORE
 * the request (the pipe reads config at run time).
 *
 * The APPROVAL-HOLD status gate is DEFERRED (it cannot withhold publication without a
 * core "held-send" change — see the config('chatom-forum.moderation') docblock), so it has no
 * pipe and no tests here.
 *
 * Covered acceptance areas:
 *   1. DEFAULT-OFF — with the shipped config a normal seated member's post publishes
 *      Sent and appears in the topic list (no regression).
 *   2. TRUST BAND — setLevel persists; ForumTrust::levelFor returns the stored level,
 *      else the config default (100); isAtLeast works.
 *   3. CONTENT-LIMITS — a below-threshold member over a links/mentions cap gets 422 and
 *      NOTHING persists; a trusted / default-trust member posting the same is unaffected.
 *   4. SCOPE — the content-limits gate never touches CHAT (non-forum-space) messages.
 *
 * Actor wiring mirrors ForumModerationTest / ForumVoteTest: a header-driven
 * ActorProvider bound via config('chatom.user.resolver') resolves the acting Actor
 * from X-Chatom-Actor. openGateTopic() seats its author as Owner (default trust 100,
 * so a topic's own first post is never gated); extra actors are seated explicitly in
 * the forum space roster with the role their scenario needs.
 */
uses(RefreshDatabase::class);

// ---------------------------------------------------------------------------
// Test actor wiring — a header-driven ActorProvider bound via config
// ---------------------------------------------------------------------------

function gateActor(string|int $id): Actor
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

            return $id === null || $id === '' ? null : gateActor($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return gateActor($id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);

    // Keep the side-effect pipes silent on Null transports by default. Tests that
    // assert the broadcast fan-out swap in the 'spy' driver explicitly.
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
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
function openGateTopic(string|int $authorId = '25f2b827-1f7f-fa7e-5a33-96421f54155f', string $title = 'Gate Topic'): array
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
 * Seat an actor on a channel with the given role in the forum space roster so the
 * send gate (membership + SendMessage grant) admits them.
 */
function seatGateMember(string $channelId, string|int $actorId, MemberRole $role = MemberRole::Member): void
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
 * Give an actor a stored trust band at the given level (below/above a gate threshold).
 */
function setGateTrust(string|int $memberId, int $level): void
{
    app(ForumMemberTrustStoreRepository::class)->setLevel(
        memberId: ActorRef::of('user', (string) $memberId),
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

    $payload = ['space' => 'forum'];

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
        $runs[] = ['type' => 'mention', 'attrs' => ['actorType' => 'user', 'actorId' => fakeId("mentioned-{$i}")]];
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

// ===========================================================================
// AC1 — DEFAULT-OFF: with the shipped config, a normal seated member publishes Sent
// ===========================================================================

it('publishes a normal member post as Sent and lists it with the shipped default config', function (): void {
    [$channelId, , $slug] = openGateTopic();

    seatGateMember($channelId, '717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    // Even a post that WOULD trip a cap (many links) publishes fine: the caps are
    // null (disabled) and approval is 0 (disabled) out of the box.
    $reply = postGateReply($channelId, '717982dd-6ff5-72fd-8e4c-2d9ceb205148', content: gateDocWithLinks(25))
        ->assertCreated();

    $messageId = (string) $reply->json('data.id');

    $message = ForumMessage::query()->findOrFail($messageId);
    expect($message->status)->toBe(MessageStatus::Sent);

    // It appears in the public (non-moderator) topic list.
    expect(gateTopicPosts($slug, '717982dd-6ff5-72fd-8e4c-2d9ceb205148'))->toContain($messageId);
});

// ===========================================================================
// AC2 — TRUST BAND: setLevel persists; levelFor returns stored else default; isAtLeast
// ===========================================================================

it('persists a stored trust level and reads it back through the ForumTrust service', function (): void {
    $store = app(ForumMemberTrustStoreRepository::class);
    $trust = app(ForumTrust::class);

    // A member with no row inherits the config default (100).
    expect($trust->levelFor(ActorRef::of('user', '6e854442-cd2a-940c-9e95-941dce4ad598')))->toBe(100);

    $band = $store->setLevel(memberId: ActorRef::of('user', '717982dd-6ff5-72fd-8e4c-2d9ceb205148'), level: 3);

    expect($band)->toBeInstanceOf(ForumMemberTrust::class)
        ->and($band->member_id)->toBe('717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->and($band->level)->toBe(3)
        ->and(ForumMemberTrust::query()->count())->toBe(1);

    // levelFor now returns the STORED level, overriding the default baseline.
    expect($trust->levelFor(ActorRef::of('user', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')))->toBe(3);

    // isAtLeast compares against the effective level.
    expect($trust->isAtLeast(ActorRef::of('user', '717982dd-6ff5-72fd-8e4c-2d9ceb205148'), 3))->toBeTrue()
        ->and($trust->isAtLeast(ActorRef::of('user', '717982dd-6ff5-72fd-8e4c-2d9ceb205148'), 4))->toBeFalse()
        ->and($trust->isAtLeast(ActorRef::of('user', '6e854442-cd2a-940c-9e95-941dce4ad598'), 100))->toBeTrue()
        ->and($trust->isAtLeast(ActorRef::of('user', '6e854442-cd2a-940c-9e95-941dce4ad598'), 101))->toBeFalse();
});

it('upserts the same single band row on a subsequent setLevel', function (): void {
    $store = app(ForumMemberTrustStoreRepository::class);

    $store->setLevel(memberId: ActorRef::of('user', '717982dd-6ff5-72fd-8e4c-2d9ceb205148'), level: 3);
    $store->setLevel(memberId: ActorRef::of('user', '717982dd-6ff5-72fd-8e4c-2d9ceb205148'), level: 42);

    expect(ForumMemberTrust::query()->count())->toBe(1)
        ->and(app(ForumTrust::class)->levelFor(ActorRef::of('user', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')))->toBe(42);
});

it('honours a lowered config default_trust_level for an unseeded member', function (): void {
    ChatomConfig::set('chatom-forum.moderation.default_trust_level', 5);

    // No stored row -> the (now lowered) config default is the effective level.
    expect(app(ForumTrust::class)->levelFor(ActorRef::of('user', 'a5fb0410-eb16-fb91-68d0-b98370c7eecd')))->toBe(5)
        ->and(app(ForumTrust::class)->isAtLeast(ActorRef::of('user', 'a5fb0410-eb16-fb91-68d0-b98370c7eecd'), 10))->toBeFalse();
});

// ===========================================================================
// AC3 — CONTENT-LIMITS: below-threshold over a cap = 422, nothing persists; a
// trusted / default-trust member posting the SAME content is unaffected.
// ===========================================================================

/**
 * The two cap kinds enforceable end-to-end through the send pipeline (links and
 * mentions are valid v1 node types; images are NOT — image nodes are outside the v1
 * DocumentValidator allowlist, so there is no images cap).
 *
 * @return array<string, array{0: string, 1: string, 2: string}>
 */
dataset('content_caps', [
    'links' => ['max_links', 'gateDocWithLinks', 'too_many_links'],
    'mentions' => ['max_mentions', 'gateDocWithMentions', 'too_many_mentions'],
]);

it('422s a below-threshold member over the cap and persists nothing', function (string $capKey, string $docFn, string $reason): void {
    ChatomConfig::set('chatom-forum.moderation.content_limits.below_trust_level', 10);
    config()->set("chatom-forum.moderation.content_limits.{$capKey}", 2);

    [$channelId] = openGateTopic();

    // A member BELOW the trust threshold (stored level 0 < 10).
    seatGateMember($channelId, 'd5aedf56-0b92-8e28-9dc4-a76d8765bc4e');
    setGateTrust('d5aedf56-0b92-8e28-9dc4-a76d8765bc4e', 0);

    $before = ForumMessage::query()->count();

    // Three of the capped node kind, over the cap of 2 -> rejected.
    postGateReply($channelId, 'd5aedf56-0b92-8e28-9dc4-a76d8765bc4e', content: $docFn(3))
        ->assertStatus(422)
        ->assertJson(['code' => 'message_rejected']);

    // NOTHING persisted — the reject rolls the send's transaction back whole.
    expect(ForumMessage::query()->count())->toBe($before);
})->with('content_caps');

it('lets a below-threshold member AT the cap through (boundary is inclusive)', function (string $capKey, string $docFn): void {
    ChatomConfig::set('chatom-forum.moderation.content_limits.below_trust_level', 10);
    config()->set("chatom-forum.moderation.content_limits.{$capKey}", 2);

    [$channelId] = openGateTopic();

    seatGateMember($channelId, 'd5aedf56-0b92-8e28-9dc4-a76d8765bc4e');
    setGateTrust('d5aedf56-0b92-8e28-9dc4-a76d8765bc4e', 0);

    // Exactly the cap (2) is allowed — only strictly OVER the cap is rejected.
    postGateReply($channelId, 'd5aedf56-0b92-8e28-9dc4-a76d8765bc4e', content: $docFn(2))->assertCreated();
})->with('content_caps');

it('never caps a member AT/ABOVE the trust threshold posting the same over-cap content', function (string $capKey, string $docFn): void {
    ChatomConfig::set('chatom-forum.moderation.content_limits.below_trust_level', 10);
    config()->set("chatom-forum.moderation.content_limits.{$capKey}", 2);

    [$channelId, , $slug] = openGateTopic();

    // A member with a stored level AT the threshold — never capped.
    seatGateMember($channelId, 'a21fda5e-a719-f17f-cf0b-a17d5d0b8a75');
    setGateTrust('a21fda5e-a719-f17f-cf0b-a17d5d0b8a75', 10);

    $trusted = postGateReply($channelId, 'a21fda5e-a719-f17f-cf0b-a17d5d0b8a75', content: $docFn(5))->assertCreated();
    $trustedId = (string) $trusted->json('data.id');

    // A member with NO row (default trust 100 >= 10) is likewise unaffected.
    seatGateMember($channelId, '9c538cc3-737a-0071-5e93-9f6be1de264e');
    $default = postGateReply($channelId, '9c538cc3-737a-0071-5e93-9f6be1de264e', content: $docFn(5))->assertCreated();
    $defaultId = (string) $default->json('data.id');

    expect(ForumMessage::query()->findOrFail($trustedId)->status)->toBe(MessageStatus::Sent)
        ->and(ForumMessage::query()->findOrFail($defaultId)->status)->toBe(MessageStatus::Sent);

    $posts = gateTopicPosts($slug, 'a21fda5e-a719-f17f-cf0b-a17d5d0b8a75');
    expect($posts)->toContain($trustedId)
        ->and($posts)->toContain($defaultId);
})->with('content_caps');

it('counts links, images and mentions from the document (the parse behind the caps)', function (): void {
    $inventory = app(ForumDocumentInventory::class);

    $doc = MessageDocument::fromArray(gateDocWithLinks(4));
    expect($inventory->linkCount($doc))->toBe(4);

    $mentions = MessageDocument::fromArray(gateDocWithMentions(3));
    expect($inventory->mentionCount($mentions))->toBe(3);

    // imageCount counts `image` nodes and is asserted directly (reserved/harmless in
    // v1): an image node is NOT a v1 allowlist node, so it can never reach
    // ContentLimitsStage over the send path (ValidateContent rejects it first) and no
    // cap consumes this count.
    $images = MessageDocument::fromArray([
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
    ChatomConfig::set('chatom-forum.moderation.content_limits.below_trust_level', 10);

    [$channelId] = openGateTopic();

    seatGateMember($channelId, 'd5aedf56-0b92-8e28-9dc4-a76d8765bc4e');
    setGateTrust('d5aedf56-0b92-8e28-9dc4-a76d8765bc4e', 0);

    postGateReply($channelId, 'd5aedf56-0b92-8e28-9dc4-a76d8765bc4e', content: gateDocWithLinks(50))->assertCreated();
});

// ===========================================================================
// AC4 — SCOPE: the content-limits gate never affects CHAT (non-forum-space) messages.
// ===========================================================================

it('never caps a low-trust message with many links (gate is forum-space only)', function (): void {
    // Content-limit caps engaged as if the forum wanted new users gated.
    ChatomConfig::set('chatom-forum.moderation.content_limits.below_trust_level', 10);
    ChatomConfig::set('chatom-forum.moderation.content_limits.max_links', 1);

    // A DEFAULT-space (chat) channel + membership; a stored trust of 0 for the sender.
    $channel = Channel::query()->create(['type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => 'bef9cf35-0a01-92ad-b592-78b4335b0ad3']);
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => 'bef9cf35-0a01-92ad-b592-78b4335b0ad3',
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);
    setGateTrust('bef9cf35-0a01-92ad-b592-78b4335b0ad3', 0);

    // A chat send over the many-links cap posts fine — the pipe early-returns for a
    // non-forum space, so the forum gate never touches chat.
    test()->postJson(
        route('chatom.messages.store', ['channel' => $channel->getKey()]),
        ['content' => gateDocWithLinks(20)],
        gateHeaders('bef9cf35-0a01-92ad-b592-78b4335b0ad3'),
    )->assertCreated();

    expect(Message::query()->count())->toBe(1)
        ->and(Message::query()->first()->status)->toBe(MessageStatus::Sent);
});

it('422s a below-threshold member editing a forum post over the cap and keeps the original body', function (string $capKey, string $docFn, string $reason): void {
    ChatomConfig::set('chatom-forum.moderation.content_limits.below_trust_level', 10);
    config()->set("chatom-forum.moderation.content_limits.{$capKey}", 2);

    [$channelId] = openGateTopic();

    $actorId = 'd5aedf56-0b92-8e28-9dc4-a76d8765bc4e';
    seatGateMember($channelId, $actorId);
    setGateTrust($actorId, 0);

    $created = postGateReply($channelId, $actorId, body: 'clean initial post')->assertCreated();
    $messageId = (string) $created->json('data.id');
    $revision = (int) $created->json('data.revision');

    test()->patchJson(
        route('chatom.messages.update', ['message' => $messageId]).'?space=forum',
        ['content' => $docFn(3), 'revision' => $revision],
        gateHeaders($actorId),
    )
        ->assertStatus(422)
        ->assertJson(['code' => 'message_rejected']);

    $fresh = ForumMessage::query()->findOrFail($messageId);
    expect($fresh->body)->toBe('clean initial post')
        ->and($fresh->revision)->toBe($revision);
})->with('content_caps');

it('allows a trusted member to edit a forum post above the low-trust cap', function (string $capKey, string $docFn): void {
    ChatomConfig::set('chatom-forum.moderation.content_limits.below_trust_level', 10);
    config()->set("chatom-forum.moderation.content_limits.{$capKey}", 2);

    [$channelId] = openGateTopic();

    $actorId = 'a21fda5e-a719-f17f-cf0b-a17d5d0b8a75';
    seatGateMember($channelId, $actorId);
    setGateTrust($actorId, 10);

    $created = postGateReply($channelId, $actorId, body: 'initial post')->assertCreated();
    $messageId = (string) $created->json('data.id');
    $revision = (int) $created->json('data.revision');

    test()->patchJson(
        route('chatom.messages.update', ['message' => $messageId]).'?space=forum',
        ['content' => $docFn(4), 'revision' => $revision],
        gateHeaders($actorId),
    )->assertOk();

    expect(ForumMessage::query()->findOrFail($messageId)->revision)->toBe($revision + 1);
})->with('content_caps');

it('cannot bypass forum content limits over HTTP by spoofing type=system', function (): void {
    ChatomConfig::set('chatom-forum.moderation.content_limits.below_trust_level', 10);
    ChatomConfig::set('chatom-forum.moderation.content_limits.max_links', 1);

    [$channelId] = openGateTopic();

    $actorId = 'd5aedf56-0b92-8e28-9dc4-a76d8765bc4e';
    seatGateMember($channelId, $actorId);
    setGateTrust($actorId, 0);

    $before = ForumMessage::query()->count();

    test()->postJson(
        route('chatom.messages.store', ['channel' => $channelId]),
        ['content' => gateDocWithLinks(5), 'type' => 'system', 'space' => 'forum'],
        gateHeaders($actorId),
    )->assertStatus(422);

    expect(ForumMessage::query()->count())->toBe($before);
});
