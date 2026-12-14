<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Internal\Policies\SpacePolicyResolver;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Data\StorageSettings;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Contracts\MessageViewerProjection;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Models\Message;
use Chatom\Reactions\Models\Reaction;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require_once dirname(__DIR__, 2).'/packages/poll/tests/Support/ViewerPollFixtures.php';

/**
 * Per-message capabilities projection. GET history / the
 * MessageResource now nest viewer_state.capabilities = { can_edit, can_delete }
 * for the acting viewer, derived at READ time from the channel-type grant matrix
 * plus a per-message ownership check. The one guarantee under test is POLICY
 * PARITY: the projected booleans EQUAL MessagePolicy::update()/delete() for the
 * same (viewer, message), so the UI affordance never drifts from the enforced
 * decision.
 *
 * Grant-matrix facts relied on (Chatom\Channels\Internal\ChannelTypePresets, `messaging`):
 *   - Member    : EditOwnMessage ✓, DeleteOwnMessage ✓, DeleteAnyMessage ✗
 *   - Moderator : EditOwnMessage ✓, DeleteOwnMessage ✓, DeleteAnyMessage ✓
 *   - Owner     : all actions (DeleteAnyMessage ✓)
 * So a plain member: can_edit(own)=true, can_delete(own)=true,
 * can_delete(foreign)=false; a moderator/owner: can_delete(foreign)=true.
 *
 * Reuses the vp* fixtures (vpActor/vpMessages/vpPlainMessage/vpHistory/vpEntry/
 * vpCountHistoryQueries) explicitly loaded from the core and poll test Support fixtures.
 * Each file configures its own header-driven ActorProvider so it also runs alone.
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');

    // Header-driven actor resolution (mirrors the poll/forum/read-path suites) so a
    // case can read AS a concrete viewer via X-Chatom-Actor. Declared per-file because
    // Pest binds beforeEach to the file, not globally.
    $resolver = new class implements ActorProvider
    {
        use ProvidesTestActorType;

        public function fromRequest(Request $request): ?Actor
        {
            $id = $request->header('X-Chatom-Actor');

            return $id === null || $id === '' ? null : vpActor($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return vpActor($id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);
});

// ---------------------------------------------------------------------------
// Fixtures — a messaging channel seating each user at an explicit role, so the
// DeleteAnyMessage / foreign-edit paths (which need a PRIVILEGED role) are
// reachable (vpChannel seats everyone as plain Member).
// ---------------------------------------------------------------------------
/**
 * A messaging channel with an active membership per (userId => MemberRole).
 *
 * @param  array<string, MemberRole>  $roles
 */
function vpcChannel(array $roles): Channel
{
    $ids = array_keys($roles);

    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => $ids[0] ?? 'ee243325-9b0f-e399-b40e-81d2c98a38b6',
    ]);

    foreach ($roles as $userId => $role) {
        ChannelMember::query()->create([
            'channel_id' => $channel->getKey(),
            'actor_type' => 'user', 'actor_id' => $userId,
            'channel_role' => $role,
            'joined_at' => now(),
            'notifications' => true,
        ]);
    }

    return $channel;
}

/**
 * The policy decision the MessageController enforces for this actor+message —
 * resolved via SpacePolicyResolver exactly as MessageController::update/destroy do.
 *
 * @return array{can_edit: bool, can_delete: bool}
 */
function vpcPolicyDecision(Actor $actor, Message $message): array
{
    $policy = app(SpacePolicyResolver::class)->forMessage($message);

    return [
        'can_edit' => $policy->update($actor, $message),
        'can_delete' => $policy->delete($actor, $message),
    ];
}

// ===========================================================================
// AC1 — can_edit: true on OWN message (member grants EditOwnMessage), false on FOREIGN
// ===========================================================================

it('sets can_edit true on the viewer OWN message and false on a foreign one (edit is own-only)', function (): void {
    $viewer = vpActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = vpcChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148' => MemberRole::Member, 'dc8f4435-2c64-e562-95f3-3e636b555252' => MemberRole::Member]);

    $own = vpPlainMessage($channel, $viewer, body: 'mine');
    $foreign = vpPlainMessage($channel, vpActor('dc8f4435-2c64-e562-95f3-3e636b555252'), body: 'theirs');

    $response = vpHistory($channel, '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertOk();

    // Member holds EditOwnMessage on the messaging type -> true on own.
    expect(vpEntry($response, (string) $own->getKey())['viewer_state']['capabilities']['can_edit'])->toBeTrue()
        // Edit is own-only regardless of grant -> false on a foreign message.
        ->and(vpEntry($response, (string) $foreign->getKey())['viewer_state']['capabilities']['can_edit'])->toBeFalse();
});

// ===========================================================================
// AC2 — can_delete: OWN reflects DeleteOwnMessage; FOREIGN reflects DeleteAnyMessage.
// ===========================================================================

it('sets can_delete true on the viewer OWN message (DeleteOwnMessage grant)', function (): void {
    $viewer = vpActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = vpcChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148' => MemberRole::Member]);

    $own = vpPlainMessage($channel, $viewer, body: 'mine');

    $entry = vpEntry(vpHistory($channel, '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertOk(), (string) $own->getKey());

    // Member holds DeleteOwnMessage -> can delete own.
    expect($entry['viewer_state']['capabilities']['can_delete'])->toBeTrue();
});

it('shows a plain member can_delete=false on a FOREIGN message (no DeleteAnyMessage grant)', function (): void {
    $viewer = vpActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = vpcChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148' => MemberRole::Member, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef' => MemberRole::Member]);

    $foreign = vpPlainMessage($channel, vpActor('02bd92fa-a38a-aa6c-c0ea-75e59937a1ef'), body: 'theirs');

    $entry = vpEntry(vpHistory($channel, '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertOk(), (string) $foreign->getKey());

    // messaging type does NOT grant DeleteAnyMessage to a plain Member.
    expect($entry['viewer_state']['capabilities']['can_delete'])->toBeFalse();
});

it('shows a moderator can_delete=true on a FOREIGN message (DeleteAnyMessage grant)', function (): void {
    $channel = vpcChannel(['d9f32dfe-9070-19c5-878e-32ec0319f32c' => MemberRole::Moderator, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef' => MemberRole::Member]);

    $foreign = vpPlainMessage($channel, vpActor('02bd92fa-a38a-aa6c-c0ea-75e59937a1ef'), body: 'theirs');

    $entry = vpEntry(vpHistory($channel, 'd9f32dfe-9070-19c5-878e-32ec0319f32c')->assertOk(), (string) $foreign->getKey());

    // Moderator holds DeleteAnyMessage on the messaging type -> may delete a foreign message.
    expect($entry['viewer_state']['capabilities']['can_delete'])->toBeTrue();
});

it('shows an owner can_delete=true on a FOREIGN message (DeleteAnyMessage grant)', function (): void {
    $channel = vpcChannel(['25f2b827-1f7f-fa7e-5a33-96421f54155f' => MemberRole::Owner, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef' => MemberRole::Member]);

    $foreign = vpPlainMessage($channel, vpActor('02bd92fa-a38a-aa6c-c0ea-75e59937a1ef'), body: 'theirs');

    $entry = vpEntry(vpHistory($channel, '25f2b827-1f7f-fa7e-5a33-96421f54155f')->assertOk(), (string) $foreign->getKey());

    expect($entry['viewer_state']['capabilities']['can_delete'])->toBeTrue();
});

// ===========================================================================
// AC3 — POLICY PARITY: projected can_edit/can_delete EQUAL the actual
// MessagePolicy::update()/delete() decision for the same (viewer, message).
// ===========================================================================

it('matches MessagePolicy on the viewer OWN message (member)', function (): void {
    $viewer = vpActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = vpcChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148' => MemberRole::Member]);

    $own = vpPlainMessage($channel, $viewer, body: 'mine');

    $projected = vpEntry(vpHistory($channel, '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertOk(), (string) $own->getKey())['viewer_state']['capabilities'];

    expect($projected)->toBe(vpcPolicyDecision($viewer, $own->refresh()));
});

it('matches MessagePolicy on a FOREIGN message for a plain member', function (): void {
    $viewer = vpActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = vpcChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148' => MemberRole::Member, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef' => MemberRole::Member]);

    $foreign = vpPlainMessage($channel, vpActor('02bd92fa-a38a-aa6c-c0ea-75e59937a1ef'), body: 'theirs');

    $projected = vpEntry(vpHistory($channel, '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertOk(), (string) $foreign->getKey())['viewer_state']['capabilities'];

    expect($projected)->toBe(vpcPolicyDecision($viewer, $foreign->refresh()));
});

it('matches MessagePolicy on a FOREIGN message for a privileged role (moderator)', function (): void {
    $viewer = vpActor('d9f32dfe-9070-19c5-878e-32ec0319f32c');
    $channel = vpcChannel(['d9f32dfe-9070-19c5-878e-32ec0319f32c' => MemberRole::Moderator, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef' => MemberRole::Member]);

    $foreign = vpPlainMessage($channel, vpActor('02bd92fa-a38a-aa6c-c0ea-75e59937a1ef'), body: 'theirs');

    $projected = vpEntry(vpHistory($channel, 'd9f32dfe-9070-19c5-878e-32ec0319f32c')->assertOk(), (string) $foreign->getKey())['viewer_state']['capabilities'];

    // No drift: the projection reproduces the moderation decision exactly.
    expect($projected)->toBe(vpcPolicyDecision($viewer, $foreign->refresh()))
        ->and($projected)->toBe(['can_edit' => false, 'can_delete' => true]);
});

it('matches MessagePolicy across a mixed page for every (viewer, message) pair', function (): void {
    // One page carrying an own message and a foreign message; assert the projection
    // equals the policy for BOTH a plain member and a moderator viewer.
    $channel = vpcChannel([
        '717982dd-6ff5-72fd-8e4c-2d9ceb205148' => MemberRole::Member,
        'd9f32dfe-9070-19c5-878e-32ec0319f32c' => MemberRole::Moderator,
        '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef' => MemberRole::Member,
    ]);

    $byMember = vpPlainMessage($channel, vpActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148'), body: 'member post');
    $byMod = vpPlainMessage($channel, vpActor('d9f32dfe-9070-19c5-878e-32ec0319f32c'), body: 'mod post');
    $byAuthor = vpPlainMessage($channel, vpActor('02bd92fa-a38a-aa6c-c0ea-75e59937a1ef'), body: 'author post');

    foreach (['717982dd-6ff5-72fd-8e4c-2d9ceb205148', 'd9f32dfe-9070-19c5-878e-32ec0319f32c'] as $actorId) {
        $viewer = vpActor($actorId);
        $response = vpHistory($channel, $actorId)->assertOk();

        foreach ([$byMember, $byMod, $byAuthor] as $message) {
            $projected = vpEntry($response, (string) $message->getKey())['viewer_state']['capabilities'];

            expect($projected)->toBe(vpcPolicyDecision($viewer, $message->refresh()));
        }
    }
});

// ===========================================================================
// AC4 — QUERY BUDGET: capabilities add a bounded, page-size-independent cost and
// REUSE the read overlay's memberOf (no doubled membership query).
// ===========================================================================

it('adds a bounded, page-size-independent overhead for capabilities (isolated with-channelId minus without)', function (): void {
    $channel = vpcChannel(['1de9b0a3-0075-ae8c-303e-b420c103c320' => MemberRole::Member, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef' => MemberRole::Member]);

    $t1 = Carbon::parse('2026-06-29 12:00:00');
    $messages = [];
    foreach (range(1, 4) as $i) {
        $messages[] = vpMessageAt($channel, vpActor('02bd92fa-a38a-aa6c-c0ea-75e59937a1ef'), $t1->copy()->addSeconds($i), body: "m-{$i}");
    }
    vpSetCursor($channel, '1de9b0a3-0075-ae8c-303e-b420c103c320', $t1->copy()->addSeconds(2));

    $space = SpaceId::from('default');
    $snapshots = app(MessageSnapshotReader::class)->findMany(
        $space,
        array_values(array_map(static fn (Message $message): MessageId => MessageId::from((string) $message->getKey()), $messages)),
    );
    $viewer = ActorRef::of('user', '1de9b0a3-0075-ae8c-303e-b420c103c320');
    $hook = app(MessageViewerProjection::class);

    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    // WITHOUT channelId: own_reactions batch only, no read/capabilities overlay.
    $queries = 0;
    $without = $hook->forPage($space, $viewer, $snapshots);
    $withoutCount = $queries;

    // WITH channelId: the SINGLE shared memberOf() (feeds BOTH the read overlay and
    // capabilities — not doubled), and one channels->find() for the channel
    // type the capability grants key on = 2. The read mark is stored directly.
    $queries = 0;
    $withState = $hook->forPage($space, $viewer, $snapshots, ChannelId::from((string) $channel->getKey()));
    $withCount = $queries;

    expect($withCount - $withoutCount)->toBe(2)
        // Without a channel: no capabilities. With it: present on every message.
        ->and($without[(string) $messages[0]->getKey()]->data ?? [])->not->toHaveKey('capabilities')
        ->and($withState[(string) $messages[0]->getKey()]->data['capabilities'])->toBeArray();
});

it('keeps the GET history query count flat as the page grows with capabilities on (no per-message N+1)', function (): void {
    $channel = vpcChannel(['1de9b0a3-0075-ae8c-303e-b420c103c320' => MemberRole::Member, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef' => MemberRole::Member]);

    $t1 = Carbon::parse('2026-06-29 12:00:00');

    // Small page (2 foreign messages).
    foreach (range(1, 2) as $i) {
        vpMessageAt($channel, vpActor('02bd92fa-a38a-aa6c-c0ea-75e59937a1ef'), $t1->copy()->addSeconds($i), body: "s-{$i}");
    }
    vpSetCursor($channel, '1de9b0a3-0075-ae8c-303e-b420c103c320', $t1->copy()->addSeconds(1));

    $small = vpCountHistoryQueries($channel, '1de9b0a3-0075-ae8c-303e-b420c103c320');

    // Grow the page 5x (8 more foreign messages).
    foreach (range(3, 10) as $i) {
        vpMessageAt($channel, vpActor('02bd92fa-a38a-aa6c-c0ea-75e59937a1ef'), $t1->copy()->addSeconds($i), body: "b-{$i}");
    }

    $large = vpCountHistoryQueries($channel, '1de9b0a3-0075-ae8c-303e-b420c103c320');

    // The capabilities concern is page-size independent; total GET count stays flat.
    expect($large)->toBe($small);
});

// ===========================================================================
// AC5 — SPARSE / omitted: capabilities omitted when channelId is null (standalone
// forPage) and when the viewer is not a member of the channel.
// ===========================================================================

it('omits capabilities when no channelId is supplied (standalone forPage path)', function (): void {
    $channel = vpcChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148' => MemberRole::Member]);
    $message = vpPlainMessage($channel, vpActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148'), body: 'post');

    $space = SpaceId::from('default');
    $snapshot = app(MessageSnapshotReader::class)->find($space, MessageId::from((string) $message->getKey()));
    $state = app(MessageViewerProjection::class)->forPage($space, ActorRef::of('user', '717982dd-6ff5-72fd-8e4c-2d9ceb205148'), $snapshot !== null ? [$snapshot] : []);

    expect($state[(string) $message->getKey()]->data ?? [])->not->toHaveKey('capabilities');
});

it('omits capabilities for a viewer who is not a member of the channel', function (): void {
    $channel = vpcChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148' => MemberRole::Member]);
    $message = vpPlainMessage($channel, vpActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148'), body: 'post');

    $space = SpaceId::from('default');
    $snapshot = app(MessageSnapshotReader::class)->find($space, MessageId::from((string) $message->getKey()));
    $state = app(MessageViewerProjection::class)->forPage(
        $space,
        ActorRef::of('user', 'dfda0d32-069b-96bf-6c4e-a352feffd1b2'),
        $snapshot !== null ? [$snapshot] : [],
        ChannelId::from((string) $channel->getKey()),
    );

    expect($state[(string) $message->getKey()]->data ?? [])->not->toHaveKey('capabilities');
});

// ===========================================================================
// AC6 — COEXISTENCE: capabilities nest ALONGSIDE read + own_reactions + poll state.
// ===========================================================================

it('carries capabilities alongside read, own_reactions and poll viewer_state on the same message', function (): void {
    $channel = vpcChannel(['1de9b0a3-0075-ae8c-303e-b420c103c320' => MemberRole::Member, '02bd92fa-a38a-aa6c-c0ea-75e59937a1ef' => MemberRole::Member]);

    $t1 = Carbon::parse('2026-06-29 12:00:00');
    Carbon::setTestNow($t1);
    $message = vpPollMessage($channel, vpActor('02bd92fa-a38a-aa6c-c0ea-75e59937a1ef'), instanceId: 'combo-poll');
    Carbon::setTestNow();

    // The reader reacts and votes on the AUTHOR's poll message, and reads past it.
    Reaction::query()->create(['message_id' => $message->getKey(), 'actor_type' => 'user', 'actor_id' => '1de9b0a3-0075-ae8c-303e-b420c103c320', 'emoji' => '🔥']);
    vpVote($message, 'combo-poll', 'A', '1de9b0a3-0075-ae8c-303e-b420c103c320', key: 'r1')->assertOk();
    vpSetCursor($channel, '1de9b0a3-0075-ae8c-303e-b420c103c320', $t1->copy()->addMinute());

    $state = vpEntry(vpHistory($channel, '1de9b0a3-0075-ae8c-303e-b420c103c320')->assertOk(), (string) $message->getKey())['viewer_state'];

    // All four overlays coexist on one message's viewer_state.
    expect($state['read'])->toBeTrue()
        ->and($state['own_reactions'])->toBe(['🔥'])
        ->and($state['poll']['combo-poll'])->toBe(['voted' => true, 'option_ids' => ['A']])
        // Foreign message: edit own-only -> false; plain member has no DeleteAnyMessage -> false.
        ->and($state['capabilities'])->toBe(['can_edit' => false, 'can_delete' => false]);
});

// ===========================================================================
// AC7 — NOT PERSISTED: reading history writes capabilities nowhere (read-time only).
// ===========================================================================

it('never persists capabilities: reading history leaves the message and member rows untouched', function (): void {
    $viewer = vpActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = vpcChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148' => MemberRole::Member]);

    $message = vpPlainMessage($channel, $viewer, body: 'post');

    $messagesTable = (new (app(StorageSettings::class)->model('message')))->getTable();
    $membersTable = (new (app(StorageSettings::class)->model('member')))->getTable();

    $messageBefore = DB::table($messagesTable)->where('id', $message->getKey())->first();
    $memberBefore = DB::table($membersTable)
        ->where('channel_id', $channel->getKey())->where('actor_id', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->first();

    $entry = vpEntry(vpHistory($channel, '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->assertOk(), (string) $message->getKey());
    expect($entry['viewer_state']['capabilities'])->toBeArray();

    $messageAfter = DB::table($messagesTable)->where('id', $message->getKey())->first();
    $memberAfter = DB::table($membersTable)
        ->where('channel_id', $channel->getKey())->where('actor_id', '717982dd-6ff5-72fd-8e4c-2d9ceb205148')->first();

    // Capabilities are read-time only: no column carries can_edit/can_delete.
    expect($messageAfter)->toEqual($messageBefore)
        ->and($memberAfter)->toEqual($memberBefore);
});
