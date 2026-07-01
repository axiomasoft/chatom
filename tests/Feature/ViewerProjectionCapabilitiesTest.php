<?php

declare(strict_types=1);

use Chatom\Contracts\Chatable;
use Chatom\Contracts\UserResolver;
use Chatom\Enums\Members\MemberRole;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Members\ChannelMember;
use Chatom\Models\Messages\Message;
use Chatom\Models\Reactions\Reaction;
use Chatom\Policies\Panels\PanelPolicyResolver;
use Chatom\Services\Viewer\ViewerProjection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Phase 3 Slice 4 — per-message capabilities projection. GET history / the
 * MessageResource now nest viewer_state.capabilities = { can_edit, can_delete }
 * for the acting viewer, derived at READ time from the channel-type grant matrix
 * plus a per-message ownership check. The one guarantee under test is POLICY
 * PARITY: the projected booleans EQUAL MessagePolicy::update()/delete() for the
 * same (viewer, message), so the UI affordance never drifts from the enforced
 * decision.
 *
 * Grant-matrix facts relied on (Chatom\Support\ChannelTypePresets, `messaging`):
 *   - Member    : EditOwnMessage ✓, DeleteOwnMessage ✓, DeleteAnyMessage ✗
 *   - Moderator : EditOwnMessage ✓, DeleteOwnMessage ✓, DeleteAnyMessage ✓
 *   - Owner     : all actions (DeleteAnyMessage ✓)
 * So a plain member: can_edit(own)=true, can_delete(own)=true,
 * can_delete(foreign)=false; a moderator/owner: can_delete(foreign)=true.
 *
 * Reuses the vp* fixtures (vpActor/vpService/vpPlainMessage/vpHistory/vpEntry/
 * vpCountHistoryQueries) defined in ViewerProjectionReadPathTest.php — Pest loads
 * every test file, so those file-scope helpers are in scope here. The header-driven
 * UserResolver wiring also lives in that file's beforeEach and applies suite-wide.
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('chatom.drivers.broadcast', 'null');

    // Header-driven actor resolution (mirrors the poll/forum/read-path suites) so a
    // case can read AS a concrete viewer via X-Chatom-Actor. Declared per-file because
    // Pest binds beforeEach to the file, not globally.
    $resolver = new class implements UserResolver
    {
        public function resolveFromRequest(Request $request): ?Chatable
        {
            $id = $request->header('X-Chatom-Actor');

            return $id === null || $id === '' ? null : vpActor($id);
        }

        public function resolveById(string|int $id): ?Chatable
        {
            return vpActor($id);
        }
    };

    config()->set('chatom.user.resolver', $resolver::class);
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
        'created_by' => $ids[0] ?? 'creator',
    ]);

    foreach ($roles as $userId => $role) {
        ChannelMember::query()->create([
            'channel_id' => $channel->getKey(),
            'user_id' => $userId,
            'channel_role' => $role,
            'joined_at' => now(),
            'notifications' => true,
        ]);
    }

    return $channel;
}

/**
 * The policy decision the MessageController enforces for this actor+message —
 * resolved via PanelPolicyResolver exactly as MessageController::update/destroy do.
 *
 * @return array{can_edit: bool, can_delete: bool}
 */
function vpcPolicyDecision(Chatable $actor, Message $message): array
{
    $policy = app(PanelPolicyResolver::class)->forMessage($message);

    return [
        'can_edit' => $policy->update($actor, $message),
        'can_delete' => $policy->delete($actor, $message),
    ];
}

// ===========================================================================
// AC1 — can_edit: true on OWN message (member grants EditOwnMessage), false on FOREIGN
// ===========================================================================

it('sets can_edit true on the viewer OWN message and false on a foreign one (edit is own-only)', function (): void {
    $viewer = vpActor('member-1');
    $channel = vpcChannel(['member-1' => MemberRole::Member, 'member-2' => MemberRole::Member]);

    $own = vpPlainMessage($channel, $viewer, body: 'mine');
    $foreign = vpPlainMessage($channel, vpActor('member-2'), body: 'theirs');

    $response = vpHistory($channel, 'member-1')->assertOk();

    // Member holds EditOwnMessage on the messaging type -> true on own.
    expect(vpEntry($response, (string) $own->getKey())['viewer_state']['capabilities']['can_edit'])->toBeTrue()
        // Edit is own-only regardless of grant -> false on a foreign message.
        ->and(vpEntry($response, (string) $foreign->getKey())['viewer_state']['capabilities']['can_edit'])->toBeFalse();
});

// ===========================================================================
// AC2 — can_delete: OWN reflects DeleteOwnMessage; FOREIGN reflects DeleteAnyMessage.
// ===========================================================================

it('sets can_delete true on the viewer OWN message (DeleteOwnMessage grant)', function (): void {
    $viewer = vpActor('member-1');
    $channel = vpcChannel(['member-1' => MemberRole::Member]);

    $own = vpPlainMessage($channel, $viewer, body: 'mine');

    $entry = vpEntry(vpHistory($channel, 'member-1')->assertOk(), (string) $own->getKey());

    // Member holds DeleteOwnMessage -> can delete own.
    expect($entry['viewer_state']['capabilities']['can_delete'])->toBeTrue();
});

it('shows a plain member can_delete=false on a FOREIGN message (no DeleteAnyMessage grant)', function (): void {
    $viewer = vpActor('member-1');
    $channel = vpcChannel(['member-1' => MemberRole::Member, 'author' => MemberRole::Member]);

    $foreign = vpPlainMessage($channel, vpActor('author'), body: 'theirs');

    $entry = vpEntry(vpHistory($channel, 'member-1')->assertOk(), (string) $foreign->getKey());

    // messaging type does NOT grant DeleteAnyMessage to a plain Member.
    expect($entry['viewer_state']['capabilities']['can_delete'])->toBeFalse();
});

it('shows a moderator can_delete=true on a FOREIGN message (DeleteAnyMessage grant)', function (): void {
    $channel = vpcChannel(['mod-1' => MemberRole::Moderator, 'author' => MemberRole::Member]);

    $foreign = vpPlainMessage($channel, vpActor('author'), body: 'theirs');

    $entry = vpEntry(vpHistory($channel, 'mod-1')->assertOk(), (string) $foreign->getKey());

    // Moderator holds DeleteAnyMessage on the messaging type -> may delete a foreign message.
    expect($entry['viewer_state']['capabilities']['can_delete'])->toBeTrue();
});

it('shows an owner can_delete=true on a FOREIGN message (DeleteAnyMessage grant)', function (): void {
    $channel = vpcChannel(['owner-1' => MemberRole::Owner, 'author' => MemberRole::Member]);

    $foreign = vpPlainMessage($channel, vpActor('author'), body: 'theirs');

    $entry = vpEntry(vpHistory($channel, 'owner-1')->assertOk(), (string) $foreign->getKey());

    expect($entry['viewer_state']['capabilities']['can_delete'])->toBeTrue();
});

// ===========================================================================
// AC3 — POLICY PARITY: projected can_edit/can_delete EQUAL the actual
// MessagePolicy::update()/delete() decision for the same (viewer, message).
// ===========================================================================

it('matches MessagePolicy on the viewer OWN message (member)', function (): void {
    $viewer = vpActor('member-1');
    $channel = vpcChannel(['member-1' => MemberRole::Member]);

    $own = vpPlainMessage($channel, $viewer, body: 'mine');

    $projected = vpEntry(vpHistory($channel, 'member-1')->assertOk(), (string) $own->getKey())['viewer_state']['capabilities'];

    expect($projected)->toBe(vpcPolicyDecision($viewer, $own->refresh()));
});

it('matches MessagePolicy on a FOREIGN message for a plain member', function (): void {
    $viewer = vpActor('member-1');
    $channel = vpcChannel(['member-1' => MemberRole::Member, 'author' => MemberRole::Member]);

    $foreign = vpPlainMessage($channel, vpActor('author'), body: 'theirs');

    $projected = vpEntry(vpHistory($channel, 'member-1')->assertOk(), (string) $foreign->getKey())['viewer_state']['capabilities'];

    expect($projected)->toBe(vpcPolicyDecision($viewer, $foreign->refresh()));
});

it('matches MessagePolicy on a FOREIGN message for a privileged role (moderator)', function (): void {
    $viewer = vpActor('mod-1');
    $channel = vpcChannel(['mod-1' => MemberRole::Moderator, 'author' => MemberRole::Member]);

    $foreign = vpPlainMessage($channel, vpActor('author'), body: 'theirs');

    $projected = vpEntry(vpHistory($channel, 'mod-1')->assertOk(), (string) $foreign->getKey())['viewer_state']['capabilities'];

    // No drift: the projection reproduces the moderation decision exactly.
    expect($projected)->toBe(vpcPolicyDecision($viewer, $foreign->refresh()))
        ->and($projected)->toBe(['can_edit' => false, 'can_delete' => true]);
});

it('matches MessagePolicy across a mixed page for every (viewer, message) pair', function (): void {
    // One page carrying an own message and a foreign message; assert the projection
    // equals the policy for BOTH a plain member and a moderator viewer.
    $channel = vpcChannel([
        'member-1' => MemberRole::Member,
        'mod-1' => MemberRole::Moderator,
        'author' => MemberRole::Member,
    ]);

    $byMember = vpPlainMessage($channel, vpActor('member-1'), body: 'member post');
    $byMod = vpPlainMessage($channel, vpActor('mod-1'), body: 'mod post');
    $byAuthor = vpPlainMessage($channel, vpActor('author'), body: 'author post');

    foreach (['member-1', 'mod-1'] as $actorId) {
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
    $channel = vpcChannel(['reader' => MemberRole::Member, 'author' => MemberRole::Member]);

    $t1 = Carbon::parse('2026-06-29 12:00:00');
    $messages = [];
    foreach (range(1, 4) as $i) {
        $messages[] = vpMessageAt($channel, vpActor('author'), $t1->copy()->addSeconds($i), body: "m-{$i}");
    }
    vpSetCursor($channel, 'reader', $t1->copy()->addSeconds(2));

    /** @var ViewerProjection $hook */
    $hook = app(ViewerProjection::class);

    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    // WITHOUT channelId: own_reactions batch only, no read/capabilities overlay.
    $queries = 0;
    $without = $hook->forPage($messages, vpActor('reader'), 'default');
    $withoutCount = $queries;

    // WITH channelId: the SINGLE shared memberOf() (feeds BOTH the read overlay and
    // capabilities — not doubled), one find() for the cursor message's created_at, and
    // one channels->find() for the channel type the capability grants key on = 3.
    $queries = 0;
    $withState = $hook->forPage($messages, vpActor('reader'), 'default', (string) $channel->getKey());
    $withCount = $queries;

    expect($withCount - $withoutCount)->toBe(3)
        // Without a channel: no capabilities. With it: present on every message.
        ->and($without[(string) $messages[0]->getKey()] ?? [])->not->toHaveKey('capabilities')
        ->and($withState[(string) $messages[0]->getKey()]['capabilities'])->toBeArray();
});

it('keeps the GET history query count flat as the page grows with capabilities on (no per-message N+1)', function (): void {
    $channel = vpcChannel(['reader' => MemberRole::Member, 'author' => MemberRole::Member]);

    $t1 = Carbon::parse('2026-06-29 12:00:00');

    // Small page (2 foreign messages).
    foreach (range(1, 2) as $i) {
        vpMessageAt($channel, vpActor('author'), $t1->copy()->addSeconds($i), body: "s-{$i}");
    }
    vpSetCursor($channel, 'reader', $t1->copy()->addSeconds(1));

    $small = vpCountHistoryQueries($channel, 'reader');

    // Grow the page 5x (8 more foreign messages).
    foreach (range(3, 10) as $i) {
        vpMessageAt($channel, vpActor('author'), $t1->copy()->addSeconds($i), body: "b-{$i}");
    }

    $large = vpCountHistoryQueries($channel, 'reader');

    // The capabilities concern is page-size independent; total GET count stays flat.
    expect($large)->toBe($small);
});

// ===========================================================================
// AC5 — SPARSE / omitted: capabilities omitted when channelId is null (standalone
// forPage) and when the viewer is not a member of the channel.
// ===========================================================================

it('omits capabilities when no channelId is supplied (standalone forPage path)', function (): void {
    $channel = vpcChannel(['member-1' => MemberRole::Member]);
    $message = vpPlainMessage($channel, vpActor('member-1'), body: 'post');

    // forPage with the default channelId=null: capabilities never appear.
    $state = app(ViewerProjection::class)->forPage([$message], vpActor('member-1'), 'default');

    expect($state[(string) $message->getKey()] ?? [])->not->toHaveKey('capabilities');
});

it('omits capabilities for a viewer who is not a member of the channel', function (): void {
    $channel = vpcChannel(['member-1' => MemberRole::Member]);
    $message = vpPlainMessage($channel, vpActor('member-1'), body: 'post');

    // 'observer' is not seated: memberOf misses, so the overlay is skipped gracefully.
    $state = app(ViewerProjection::class)->forPage(
        [$message],
        vpActor('observer'),
        'default',
        (string) $channel->getKey(),
    );

    expect($state[(string) $message->getKey()] ?? [])->not->toHaveKey('capabilities');
});

// ===========================================================================
// AC6 — COEXISTENCE: capabilities nest ALONGSIDE read + own_reactions + poll state.
// ===========================================================================

it('carries capabilities alongside read, own_reactions and poll viewer_state on the same message', function (): void {
    $channel = vpcChannel(['reader' => MemberRole::Member, 'author' => MemberRole::Member]);

    $t1 = Carbon::parse('2026-06-29 12:00:00');
    Carbon::setTestNow($t1);
    $message = vpPollMessage($channel, vpActor('author'), instanceId: 'combo-poll');
    Carbon::setTestNow();

    // The reader reacts and votes on the AUTHOR's poll message, and reads past it.
    Reaction::query()->create(['message_id' => $message->getKey(), 'user_id' => 'reader', 'emoji' => '🔥']);
    vpVote($message, 'combo-poll', 'A', 'reader', key: 'r1')->assertOk();
    vpSetCursor($channel, 'reader', $t1->copy()->addMinute());

    $state = vpEntry(vpHistory($channel, 'reader')->assertOk(), (string) $message->getKey())['viewer_state'];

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
    $viewer = vpActor('member-1');
    $channel = vpcChannel(['member-1' => MemberRole::Member]);

    $message = vpPlainMessage($channel, $viewer, body: 'post');

    $messagesTable = (new Message)->getTable();
    $membersTable = (new ChannelMember)->getTable();

    $messageBefore = DB::table($messagesTable)->where('id', $message->getKey())->first();
    $memberBefore = DB::table($membersTable)
        ->where('channel_id', $channel->getKey())->where('user_id', 'member-1')->first();

    $entry = vpEntry(vpHistory($channel, 'member-1')->assertOk(), (string) $message->getKey());
    expect($entry['viewer_state']['capabilities'])->toBeArray();

    $messageAfter = DB::table($messagesTable)->where('id', $message->getKey())->first();
    $memberAfter = DB::table($membersTable)
        ->where('channel_id', $channel->getKey())->where('user_id', 'member-1')->first();

    // Capabilities are read-time only: no column carries can_edit/can_delete.
    expect($messageAfter)->toEqual($messageBefore)
        ->and($memberAfter)->toEqual($memberBefore);
});
