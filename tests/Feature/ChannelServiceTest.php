<?php

declare(strict_types=1);

use Chatom\Contracts\Chatable;
use Chatom\Data\CreateChannelData;
use Chatom\Data\QueryChannelsData;
use Chatom\Enums\MemberRole;
use Chatom\Events\ChannelArchived;
use Chatom\Events\ChannelCreated;
use Chatom\Events\MemberAdded;
use Chatom\Events\MemberRemoved;
use Chatom\Events\MemberRoleChanged;
use Chatom\Models\Channel;
use Chatom\Models\ChannelMember;
use Chatom\Services\ChannelService;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;

/**
 * Drives ChannelService end-to-end on the default panel against the real SQLite
 * schema: channel + roster creation with the ChannelCreated/MemberAdded fan-out,
 * the deterministic idempotent direct() get-or-create (D15), cursor-paginated
 * listing, and the membership lifecycle (add/remove/role/mute/archive/delete).
 * The actor is a Chatable stub — no real users table.
 */
uses(RefreshDatabase::class);

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * Minimal Chatable test double mirroring MessagePipelineTest: the service takes a
 * participant object (not an id) for direct() / add / remove / role / mute.
 */
function channelActor(string|int $id = 'actor-1', string $name = 'Alice'): Chatable
{
    return new class($id, $name) implements Chatable
    {
        public function __construct(
            private readonly string|int $id,
            private readonly string $name,
        ) {}

        public function getChatomId(): string|int
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return $this->name;
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

function channelService(): ChannelService
{
    return app(ChannelService::class);
}

// ---------------------------------------------------------------------------
// create — channel + roster, ChannelCreated + one MemberAdded per seated member
// ---------------------------------------------------------------------------

it('creates a channel, seats the creator as Owner plus the member roster', function (): void {
    $channel = channelService()->create(new CreateChannelData(
        type: 'messaging',
        createdBy: 'creator-1',
        name: 'General',
        memberIds: ['member-2', 'member-3'],
    ));

    expect($channel)->toBeInstanceOf(Channel::class)
        ->and($channel->exists)->toBeTrue()
        ->and($channel->type)->toBe('messaging')
        ->and($channel->name)->toBe('General')
        ->and((string) $channel->created_by)->toBe('creator-1');

    $members = ChannelMember::query()->where('channel_id', $channel->getKey())->get();

    expect($members)->toHaveCount(3)
        ->and($members->firstWhere('user_id', 'creator-1')->channel_role)->toBe(MemberRole::Owner)
        ->and($members->firstWhere('user_id', 'member-2')->channel_role)->toBe(MemberRole::Member)
        ->and($members->firstWhere('user_id', 'member-3')->channel_role)->toBe(MemberRole::Member);
});

it('fires ChannelCreated once and one MemberAdded per seated member on create', function (): void {
    Event::fake([ChannelCreated::class, MemberAdded::class]);

    $channel = channelService()->create(new CreateChannelData(
        type: 'messaging',
        createdBy: 'creator-1',
        memberIds: ['member-2', 'member-3'],
    ));

    Event::assertDispatched(ChannelCreated::class, function (ChannelCreated $event) use ($channel): bool {
        return $event->channel->getKey() === $channel->getKey();
    });
    Event::assertDispatchedTimes(ChannelCreated::class, 1);

    // creator (Owner) + the two roster members = 3 seatings.
    Event::assertDispatchedTimes(MemberAdded::class, 3);
});

it('does not seat the creator twice when they appear in memberIds', function (): void {
    $channel = channelService()->create(new CreateChannelData(
        type: 'messaging',
        createdBy: 'creator-1',
        memberIds: ['creator-1', 'member-2'],
    ));

    $members = ChannelMember::query()->where('channel_id', $channel->getKey())->get();

    expect($members)->toHaveCount(2)
        ->and($members->firstWhere('user_id', 'creator-1')->channel_role)->toBe(MemberRole::Owner);
});

// ---------------------------------------------------------------------------
// direct — deterministic, idempotent, order-independent (D15)
// ---------------------------------------------------------------------------

it('creates a frozen direct channel with both participants seated', function (): void {
    $a = channelActor('user-a');
    $b = channelActor('user-b');

    $channel = channelService()->direct($a, $b);

    expect($channel->type)->toBe('direct')
        ->and($channel->frozen)->toBeTrue();

    $members = ChannelMember::query()->where('channel_id', $channel->getKey())->get();

    expect($members)->toHaveCount(2)
        ->and($members->pluck('user_id')->map(fn ($id): string => (string) $id)->all())
        ->toContain('user-a', 'user-b');
});

it('is idempotent on direct(): a second call returns the same channel, no duplicate', function (): void {
    $a = channelActor('user-a');
    $b = channelActor('user-b');

    $first = channelService()->direct($a, $b);
    $second = channelService()->direct($a, $b);

    expect($second->getKey())->toBe($first->getKey())
        ->and(Channel::query()->where('type', 'direct')->count())->toBe(1)
        ->and(ChannelMember::query()->where('channel_id', $first->getKey())->count())->toBe(2);
});

it('resolves the same direct channel regardless of participant order (a,b)==(b,a)', function (): void {
    $a = channelActor('user-a');
    $b = channelActor('user-b');

    $ab = channelService()->direct($a, $b);
    $ba = channelService()->direct($b, $a);

    expect($ba->getKey())->toBe($ab->getKey())
        ->and(Channel::query()->where('type', 'direct')->count())->toBe(1);
});

// ---------------------------------------------------------------------------
// query — cursor-paginated channels the actor belongs to
// ---------------------------------------------------------------------------

it('returns a cursor paginator of the channels the actor belongs to', function (): void {
    $actor = channelActor('viewer');

    foreach (range(1, 3) as $i) {
        Carbon::setTestNow('2026-06-29 12:00:00');

        $channel = channelService()->create(new CreateChannelData(
            type: 'messaging',
            createdBy: 'viewer',
            name: "Room {$i}",
        ));

        // The list orders by last_message_at; stamp it so freshly-created rooms
        // sort deterministically (a channel only gets this once a message lands).
        $channel->forceFill(['last_message_at' => now()->addSeconds($i)])->save();
    }

    // A channel the actor is NOT a member of must not appear.
    channelService()->create(new CreateChannelData(type: 'messaging', createdBy: 'someone-else'));

    Carbon::setTestNow();

    $page = channelService()->query($actor, new QueryChannelsData(limit: 2));

    expect($page)->toBeInstanceOf(CursorPaginator::class)
        ->and($page->items())->toHaveCount(2)
        ->and($page->hasMorePages())->toBeTrue()
        // Only the actor's own channels are listed.
        ->and(collect($page->items())->every(fn (Channel $channel): bool => (string) $channel->created_by === 'viewer'))
        ->toBeTrue();

    $next = channelService()->query($actor, new QueryChannelsData(cursor: $page->nextCursor()->encode(), limit: 2));

    expect($next->items())->toHaveCount(1);
});

// ---------------------------------------------------------------------------
// addMember
// ---------------------------------------------------------------------------

it('adds a member and fires MemberAdded', function (): void {
    Event::fake([MemberAdded::class]);

    $channel = channelService()->create(new CreateChannelData(type: 'messaging', createdBy: 'creator-1'));

    $member = channelService()->addMember($channel, channelActor('joiner'), MemberRole::Moderator);

    expect($member)->toBeInstanceOf(ChannelMember::class)
        ->and((string) $member->user_id)->toBe('joiner')
        ->and($member->channel_role)->toBe(MemberRole::Moderator)
        ->and($member->left_at)->toBeNull();

    Event::assertDispatched(MemberAdded::class, function (MemberAdded $event): bool {
        return (string) $event->member->user_id === 'joiner';
    });
});

// ---------------------------------------------------------------------------
// removeMember — soft (left_at) + MemberRemoved
// ---------------------------------------------------------------------------

it('soft-removes a member (left_at stamped) and fires MemberRemoved', function (): void {
    Event::fake([MemberRemoved::class]);

    $channel = channelService()->create(new CreateChannelData(
        type: 'messaging',
        createdBy: 'creator-1',
        memberIds: ['leaver'],
    ));

    channelService()->removeMember($channel, channelActor('leaver'));

    $member = ChannelMember::query()
        ->where('channel_id', $channel->getKey())
        ->where('user_id', 'leaver')
        ->first();

    expect($member->left_at)->not->toBeNull()
        ->and($member->left_at)->toBeInstanceOf(Carbon::class);

    Event::assertDispatched(MemberRemoved::class, function (MemberRemoved $event): bool {
        return (string) $event->userId === 'leaver';
    });
});

// ---------------------------------------------------------------------------
// updateRole — MemberRoleChanged carries the previous role
// ---------------------------------------------------------------------------

it('updates a member role and fires MemberRoleChanged with the previous role', function (): void {
    Event::fake([MemberRoleChanged::class]);

    $channel = channelService()->create(new CreateChannelData(
        type: 'messaging',
        createdBy: 'creator-1',
        memberIds: ['promoted'],
    ));

    $member = channelService()->updateRole($channel, channelActor('promoted'), MemberRole::Moderator);

    expect($member->channel_role)->toBe(MemberRole::Moderator);

    Event::assertDispatched(MemberRoleChanged::class, function (MemberRoleChanged $event): bool {
        return (string) $event->member->user_id === 'promoted'
            && $event->member->channel_role === MemberRole::Moderator
            && $event->previousRole === MemberRole::Member;
    });
});

// ---------------------------------------------------------------------------
// mute / unmute — muted_until pointer
// ---------------------------------------------------------------------------

it('mutes a member until a given time and clears it on unmute', function (): void {
    Carbon::setTestNow('2026-06-29 12:00:00');

    $channel = channelService()->create(new CreateChannelData(
        type: 'messaging',
        createdBy: 'creator-1',
        memberIds: ['noisy'],
    ));

    $until = now()->addHour();

    $muted = channelService()->mute($channel, channelActor('noisy'), $until);

    expect($muted->muted_until)->not->toBeNull()
        ->and($muted->muted_until->equalTo($until))->toBeTrue()
        ->and($muted->fresh()->muted_until)->not->toBeNull();

    $unmuted = channelService()->unmute($channel, channelActor('noisy'));

    expect($unmuted->muted_until)->toBeNull()
        ->and($unmuted->fresh()->muted_until)->toBeNull();
});

// ---------------------------------------------------------------------------
// archive / unarchive — ChannelArchived(true|false)
// ---------------------------------------------------------------------------

it('archives a channel (archived_at) and fires ChannelArchived(true)', function (): void {
    Event::fake([ChannelArchived::class]);

    $channel = channelService()->create(new CreateChannelData(type: 'messaging', createdBy: 'creator-1'));

    channelService()->archive($channel);

    expect($channel->fresh()->archived_at)->not->toBeNull();

    Event::assertDispatched(ChannelArchived::class, function (ChannelArchived $event) use ($channel): bool {
        return $event->channel->getKey() === $channel->getKey() && $event->archived === true;
    });
});

it('unarchives a channel (clears archived_at) and fires ChannelArchived(false)', function (): void {
    $channel = channelService()->create(new CreateChannelData(type: 'messaging', createdBy: 'creator-1'));
    channelService()->archive($channel);

    Event::fake([ChannelArchived::class]);

    $unarchived = channelService()->unarchive($channel);

    expect($unarchived->fresh()->archived_at)->toBeNull();

    Event::assertDispatched(ChannelArchived::class, function (ChannelArchived $event): bool {
        return $event->archived === false;
    });
});

it('excludes archived channels from query() unless includeArchived is set', function (): void {
    $actor = channelActor('viewer');

    $kept = channelService()->create(new CreateChannelData(type: 'messaging', createdBy: 'viewer'));
    $archived = channelService()->create(new CreateChannelData(type: 'messaging', createdBy: 'viewer'));
    channelService()->archive($archived);

    $visible = collect(channelService()->query($actor, new QueryChannelsData)->items())
        ->map(fn (Channel $channel): mixed => $channel->getKey())
        ->all();

    expect($visible)->toContain($kept->getKey())
        ->and($visible)->not->toContain($archived->getKey());

    $all = collect(channelService()->query($actor, new QueryChannelsData(includeArchived: true))->items())
        ->map(fn (Channel $channel): mixed => $channel->getKey())
        ->all();

    expect($all)->toContain($archived->getKey());
});

// ---------------------------------------------------------------------------
// delete
// ---------------------------------------------------------------------------
//
// NOTE (discrepancy with spec): the spec says delete() should be SOFT, but the
// default-panel channels table carries no deleted_at column and the Channel model
// does not use SoftDeletes — so delete() hard-deletes the row. This test pins the
// ACTUAL behaviour (row removed entirely); the spec/code mismatch is reported.
// ---------------------------------------------------------------------------

it('deletes a channel via delete() (hard delete: row removed, no soft trash)', function (): void {
    $channel = channelService()->create(new CreateChannelData(type: 'messaging', createdBy: 'creator-1'));
    $key = $channel->getKey();

    channelService()->delete($channel);

    expect(Channel::query()->whereKey($key)->exists())->toBeFalse()
        // No SoftDeletes on Channel: the row is gone for good, not merely trashed.
        ->and(in_array('Illuminate\Database\Eloquent\SoftDeletes', class_uses_recursive(Channel::class), true))
        ->toBeFalse();
});
