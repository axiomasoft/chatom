<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Events\ChannelArchived;
use Chatom\Channels\Events\ChannelCreated;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Internal\Data\CreateChannelInput;
use Chatom\Channels\Internal\Data\QueryChannelsInput;
use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Events\MemberAdded;
use Chatom\Members\Events\MemberRemoved;
use Chatom\Members\Events\MemberRoleChanged;
use Chatom\Members\Exceptions\MembershipTransitionException;
use Chatom\Members\Models\ChannelMember;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;

/**
 * Drives ChannelService end-to-end on the default space against the real SQLite
 * schema: channel + roster creation with the ChannelCreated/MemberAdded fan-out,
 * the deterministic idempotent direct() get-or-create, cursor-paginated
 * listing, and the membership lifecycle (add/remove/role/mute/archive/delete).
 * The actor is a Actor stub — no real users table.
 */
uses(RefreshDatabase::class);

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * Minimal Actor test double mirroring MessagePipelineTest: the service takes a
 * member object (not an id) for direct() / add / remove / role / mute.
 */
function channelActor(string|int $id = 'd3d4e2cb-8e0c-ea66-8cc2-1379ac3a7686', string $name = 'Alice'): Actor
{
    return new class($id, $name) implements Actor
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
    $channel = channelService()->create(new CreateChannelInput(
        type: 'messaging',
        createdBy: ActorRef::of('user', '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49'),
        name: 'General',
        memberIds: [ActorRef::of('user', 'dc8f4435-2c64-e562-95f3-3e636b555252'), ActorRef::of('user', '87d7fb39-42de-bc5c-1a11-682f600495ee')],
    ));

    expect($channel)->toBeInstanceOf(Channel::class)
        ->and($channel->exists)->toBeTrue()
        ->and($channel->type)->toBe('messaging')
        ->and($channel->name)->toBe('General')
        ->and((string) $channel->created_by_id)->toBe('7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49');

    $members = ChannelMember::query()->where('channel_id', $channel->getKey())->get();

    expect($members)->toHaveCount(3)
        ->and($members->firstWhere('actor_id', '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49')->channel_role)->toBe(MemberRole::Owner)
        ->and($members->firstWhere('actor_id', 'dc8f4435-2c64-e562-95f3-3e636b555252')->channel_role)->toBe(MemberRole::Member)
        ->and($members->firstWhere('actor_id', '87d7fb39-42de-bc5c-1a11-682f600495ee')->channel_role)->toBe(MemberRole::Member);
});

it('fires ChannelCreated once and one MemberAdded per seated member on create', function (): void {
    Event::fake([ChannelCreated::class, MemberAdded::class]);

    $channel = channelService()->create(new CreateChannelInput(
        type: 'messaging',
        createdBy: ActorRef::of('user', '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49'),
        memberIds: [ActorRef::of('user', 'dc8f4435-2c64-e562-95f3-3e636b555252'), ActorRef::of('user', '87d7fb39-42de-bc5c-1a11-682f600495ee')],
    ));

    Event::assertDispatched(ChannelCreated::class, function (ChannelCreated $event) use ($channel): bool {
        return $event->channel->id->value === (string) $channel->getKey();
    });
    Event::assertDispatchedTimes(ChannelCreated::class, 1);

    // creator (Owner) + the two roster members = 3 seatings.
    Event::assertDispatchedTimes(MemberAdded::class, 3);
});

it('does not seat the creator twice when they appear in memberIds', function (): void {
    $channel = channelService()->create(new CreateChannelInput(
        type: 'messaging',
        createdBy: ActorRef::of('user', '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49'),
        memberIds: [ActorRef::of('user', '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49'), ActorRef::of('user', 'dc8f4435-2c64-e562-95f3-3e636b555252')],
    ));

    $members = ChannelMember::query()->where('channel_id', $channel->getKey())->get();

    expect($members)->toHaveCount(2)
        ->and($members->firstWhere('actor_id', '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49')->channel_role)->toBe(MemberRole::Owner);
});

// ---------------------------------------------------------------------------
// direct — deterministic, idempotent, order-independent
// ---------------------------------------------------------------------------

it('creates a frozen direct channel with both members seated', function (): void {
    $a = channelActor('ba513e5d-1619-1430-cd09-0b44b34598d5');
    $b = channelActor('2549140f-3853-bbd8-0593-0f68ab627390');

    $channel = channelService()->direct($a, $b);

    expect($channel->type)->toBe('direct')
        ->and($channel->frozen)->toBeTrue();

    $members = ChannelMember::query()->where('channel_id', $channel->getKey())->get();

    expect($members)->toHaveCount(2)
        ->and($members->pluck('actor_id')->map(fn ($id): string => (string) $id)->all())
        ->toContain('ba513e5d-1619-1430-cd09-0b44b34598d5', '2549140f-3853-bbd8-0593-0f68ab627390');
});

it('is idempotent on direct(): a second call returns the same channel, no duplicate', function (): void {
    $a = channelActor('ba513e5d-1619-1430-cd09-0b44b34598d5');
    $b = channelActor('2549140f-3853-bbd8-0593-0f68ab627390');

    $first = channelService()->direct($a, $b);
    $second = channelService()->direct($a, $b);

    expect($second->getKey())->toBe($first->getKey())
        ->and(Channel::query()->where('type', 'direct')->count())->toBe(1)
        ->and(ChannelMember::query()->where('channel_id', $first->getKey())->count())->toBe(2);
});

it('resolves the same direct channel regardless of member order (a,b)==(b,a)', function (): void {
    $a = channelActor('ba513e5d-1619-1430-cd09-0b44b34598d5');
    $b = channelActor('2549140f-3853-bbd8-0593-0f68ab627390');

    $ab = channelService()->direct($a, $b);
    $ba = channelService()->direct($b, $a);

    expect($ba->getKey())->toBe($ab->getKey())
        ->and(Channel::query()->where('type', 'direct')->count())->toBe(1);
});

// ---------------------------------------------------------------------------
// query — cursor-paginated channels the actor belongs to
// ---------------------------------------------------------------------------

it('returns a cursor paginator of the channels the actor belongs to', function (): void {
    $actor = channelActor('4b2a1529-867b-8d69-7685-b1722ccd0149');

    foreach (range(1, 3) as $i) {
        Carbon::setTestNow('2026-06-29 12:00:00');

        $channel = channelService()->create(new CreateChannelInput(
            type: 'messaging',
            createdBy: ActorRef::of('user', '4b2a1529-867b-8d69-7685-b1722ccd0149'),
            name: "channel {$i}",
        ));

        // The list orders by last_message_at; stamp it so freshly-created rooms
        // sort deterministically (a channel only gets this once a message lands).
        $channel->forceFill(['last_message_at' => now()->addSeconds($i)])->save();
    }

    // A channel the actor is NOT a member of must not appear.
    channelService()->create(new CreateChannelInput(type: 'messaging', createdBy: ActorRef::of('user', '2bb75db2-8b66-54f8-3fa4-be70f6dc6bfc')));

    Carbon::setTestNow();

    $page = channelService()->query($actor, new QueryChannelsInput(limit: 2));

    expect($page)->toBeInstanceOf(CursorPaginator::class)
        ->and($page->items())->toHaveCount(2)
        ->and($page->hasMorePages())->toBeTrue()
        // Only the actor's own channels are listed.
        ->and(collect($page->items())->every(fn (Channel $channel): bool => (string) $channel->created_by_id === '4b2a1529-867b-8d69-7685-b1722ccd0149'))
        ->toBeTrue();

    $next = channelService()->query($actor, new QueryChannelsInput(cursor: $page->nextCursor()->encode(), limit: 2));

    expect($next->items())->toHaveCount(1);

    request()->merge(['cursor' => $page->nextCursor()->encode()]);
    $again = channelService()->query($actor, new QueryChannelsInput(limit: 2));
    expect($again->pluck('id')->all())->toBe($page->pluck('id')->all());
});

it('starts the member list at the first page even when the host request is on another page', function (): void {
    $channel = channelService()->create(new CreateChannelInput(
        type: 'messaging',
        createdBy: ActorRef::of('user', '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49'),
        memberIds: [ActorRef::of('user', 'dc8f4435-2c64-e562-95f3-3e636b555252')],
    ));
    $repository = app(ChannelRepository::class);
    $id = (string) $channel->getKey();
    $first = $repository->paginateMembers($id, limit: 1);
    $cursor = $first->nextCursor()->encode();

    request()->merge(['cursor' => $cursor]);
    $again = $repository->paginateMembers($id, limit: 1);
    $next = $repository->paginateMembers($id, cursor: $cursor, limit: 1);

    expect($again->items()[0]->getKey())->toBe($first->items()[0]->getKey())
        ->and($next->items()[0]->getKey())->not->toBe($first->items()[0]->getKey())
        ->and($next->nextCursor())->toBeNull();
});

// ---------------------------------------------------------------------------
// addMember
// ---------------------------------------------------------------------------

it('adds a member and fires MemberAdded', function (): void {
    Event::fake([MemberAdded::class]);

    $owner = channelActor('7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49');
    $channel = channelService()->create(new CreateChannelInput(type: 'messaging', createdBy: ActorRef::of('user', '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49')));

    $member = channelService()->addMember(
        channel: $channel,
        actor: channelActor('b856b4dc-fe88-cedf-7f61-6034d4485c33'),
        role: MemberRole::Moderator,
        caller: $owner,
    );

    expect($member)->toBeInstanceOf(ChannelMember::class)
        ->and((string) $member->actor_id)->toBe('b856b4dc-fe88-cedf-7f61-6034d4485c33')
        ->and($member->channel_role)->toBe(MemberRole::Moderator)
        ->and($member->left_at)->toBeNull();

    Event::assertDispatched(MemberAdded::class, function (MemberAdded $event): bool {
        return (string) $event->member->actor->id === 'b856b4dc-fe88-cedf-7f61-6034d4485c33';
    });
});

it('does not fire MemberAdded when the same seat is added again unchanged', function (): void {
    Event::fake([MemberAdded::class]);

    $owner = channelActor('7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49');
    $target = channelActor('b856b4dc-fe88-cedf-7f61-6034d4485c33');
    $channel = channelService()->create(new CreateChannelInput(type: 'messaging', createdBy: ActorRef::of('user', '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49')));

    channelService()->addMember(channel: $channel, actor: $target, role: MemberRole::Moderator, caller: $owner);

    Event::assertDispatchedTimes(MemberAdded::class, 2);

    channelService()->addMember(channel: $channel, actor: $target, role: MemberRole::Moderator, caller: $owner);

    Event::assertDispatchedTimes(MemberAdded::class, 2);
});

it('rejects add with a different role for an already-active seat', function (): void {
    $owner = channelActor('7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49');
    $target = channelActor('b856b4dc-fe88-cedf-7f61-6034d4485c33');
    $channel = channelService()->create(new CreateChannelInput(
        type: 'messaging',
        createdBy: ActorRef::of('user', '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49'),
        memberIds: [ActorRef::of('user', 'b856b4dc-fe88-cedf-7f61-6034d4485c33')],
    ));

    channelService()->addMember(
        channel: $channel,
        actor: $target,
        role: MemberRole::Owner,
        caller: $owner,
    );
})->throws(MembershipTransitionException::class);

// ---------------------------------------------------------------------------
// removeMember — soft (left_at) + MemberRemoved
// ---------------------------------------------------------------------------

it('soft-removes a member (left_at stamped) and fires MemberRemoved', function (): void {
    Event::fake([MemberRemoved::class]);

    $channel = channelService()->create(new CreateChannelInput(
        type: 'messaging',
        createdBy: ActorRef::of('user', '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49'),
        memberIds: [ActorRef::of('user', 'e5298c13-f338-1611-1854-672becf3331d')],
    ));

    channelService()->removeMember($channel, channelActor('e5298c13-f338-1611-1854-672becf3331d'));

    $member = ChannelMember::query()
        ->where('channel_id', $channel->getKey())
        ->where('actor_id', 'e5298c13-f338-1611-1854-672becf3331d')
        ->first();

    expect($member->left_at)->not->toBeNull()
        ->and($member->left_at)->toBeInstanceOf(Carbon::class);

    Event::assertDispatched(MemberRemoved::class, function (MemberRemoved $event): bool {
        return $event->member->id === 'e5298c13-f338-1611-1854-672becf3331d';
    });
});

// ---------------------------------------------------------------------------
// updateRole — MemberRoleChanged carries the previous role
// ---------------------------------------------------------------------------

it('updates a member role and fires MemberRoleChanged with the previous role', function (): void {
    Event::fake([MemberRoleChanged::class]);

    $channel = channelService()->create(new CreateChannelInput(
        type: 'messaging',
        createdBy: ActorRef::of('user', '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49'),
        memberIds: [ActorRef::of('user', '1fe57d62-02c7-cfbb-0ee3-44b1e0a6fb37')],
    ));

    $member = channelService()->updateRole(
        channel: $channel,
        actor: channelActor('1fe57d62-02c7-cfbb-0ee3-44b1e0a6fb37'),
        role: MemberRole::Moderator,
        expectedRevision: 1,
        caller: channelActor('7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49'),
    );

    expect($member->channel_role)->toBe(MemberRole::Moderator);

    Event::assertDispatched(MemberRoleChanged::class, function (MemberRoleChanged $event): bool {
        return (string) $event->member->actor->id === '1fe57d62-02c7-cfbb-0ee3-44b1e0a6fb37'
            && $event->member->role === MemberRole::Moderator
            && $event->previousRole === MemberRole::Member;
    });
});

// ---------------------------------------------------------------------------
// mute / unmute — muted_until pointer
// ---------------------------------------------------------------------------

it('mutes a member until a given time and clears it on unmute', function (): void {
    Carbon::setTestNow('2026-06-29 12:00:00');

    $channel = channelService()->create(new CreateChannelInput(
        type: 'messaging',
        createdBy: ActorRef::of('user', '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49'),
        memberIds: [ActorRef::of('user', '5f2bc8db-49c9-98db-9503-b97f3c005f25')],
    ));

    $until = now()->addHour();

    $muted = channelService()->mute($channel, channelActor('5f2bc8db-49c9-98db-9503-b97f3c005f25'), $until);

    expect($muted->muted_until)->not->toBeNull()
        ->and($muted->muted_until->equalTo($until))->toBeTrue()
        ->and($muted->fresh()->muted_until)->not->toBeNull();

    $unmuted = channelService()->unmute($channel, channelActor('5f2bc8db-49c9-98db-9503-b97f3c005f25'));

    expect($unmuted->muted_until)->toBeNull()
        ->and($unmuted->fresh()->muted_until)->toBeNull();
});

// ---------------------------------------------------------------------------
// archive / unarchive — ChannelArchived(true|false)
// ---------------------------------------------------------------------------

it('archives a channel (archived_at) and fires ChannelArchived(true)', function (): void {
    Event::fake([ChannelArchived::class]);

    $channel = channelService()->create(new CreateChannelInput(type: 'messaging', createdBy: ActorRef::of('user', '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49')));

    channelService()->archive($channel, channelActor((string) $channel->created_by_id), (int) $channel->revision);

    expect($channel->fresh()->archived_at)->not->toBeNull();

    Event::assertDispatched(ChannelArchived::class, function (ChannelArchived $event) use ($channel): bool {
        return $event->channel->id->value === (string) $channel->getKey() && $event->archived === true;
    });
});

it('unarchives a channel (clears archived_at) and fires ChannelArchived(false)', function (): void {
    $channel = channelService()->create(new CreateChannelInput(type: 'messaging', createdBy: ActorRef::of('user', '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49')));
    channelService()->archive($channel, channelActor((string) $channel->created_by_id), (int) $channel->revision);

    Event::fake([ChannelArchived::class]);

    $unarchived = channelService()->unarchive($channel, channelActor((string) $channel->created_by_id), (int) $channel->fresh()->revision);

    expect($unarchived->fresh()->archived_at)->toBeNull();

    Event::assertDispatched(ChannelArchived::class, function (ChannelArchived $event): bool {
        return $event->archived === false;
    });
});

it('excludes archived channels from query() unless includeArchived is set', function (): void {
    $actor = channelActor('4b2a1529-867b-8d69-7685-b1722ccd0149');

    $kept = channelService()->create(new CreateChannelInput(type: 'messaging', createdBy: ActorRef::of('user', '4b2a1529-867b-8d69-7685-b1722ccd0149')));
    $archived = channelService()->create(new CreateChannelInput(type: 'messaging', createdBy: ActorRef::of('user', '4b2a1529-867b-8d69-7685-b1722ccd0149')));
    channelService()->archive($archived, $actor, (int) $archived->revision);

    $visible = collect(channelService()->query($actor, new QueryChannelsInput)->items())
        ->map(fn (Channel $channel): mixed => $channel->getKey())
        ->all();

    expect($visible)->toContain($kept->getKey())
        ->and($visible)->not->toContain($archived->getKey());

    $all = collect(channelService()->query($actor, new QueryChannelsInput(includeArchived: true))->items())
        ->map(fn (Channel $channel): mixed => $channel->getKey())
        ->all();

    expect($all)->toContain($archived->getKey());
});

// ---------------------------------------------------------------------------
// delete — soft (deleted_at tombstone), consistent with messages (per spec)
// ---------------------------------------------------------------------------

it('soft-deletes a channel via delete() (deleted_at stamped, row recoverable)', function (): void {
    $channel = channelService()->create(new CreateChannelInput(type: 'messaging', createdBy: ActorRef::of('user', '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49')));
    $key = $channel->getKey();

    channelService()->delete($channel, channelActor((string) $channel->created_by_id), (int) $channel->revision);

    // The default query scope hides trashed rows, but withTrashed() still finds it.
    expect(Channel::query()->whereKey($key)->exists())->toBeFalse()
        ->and($channel->trashed())->toBeTrue()
        ->and($channel->deleted_at)->not->toBeNull()
        ->and(Channel::withTrashed()->whereKey($key)->exists())->toBeTrue()
        // Channel uses SoftDeletes, mirroring Message.
        ->and(in_array('Illuminate\Database\Eloquent\SoftDeletes', class_uses_recursive(Channel::class), true))
        ->toBeTrue();
});
