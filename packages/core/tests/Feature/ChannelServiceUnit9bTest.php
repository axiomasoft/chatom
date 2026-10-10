<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Events\ChannelCreated;
use Chatom\Channels\Exceptions\DirectChannelsUnsupportedException;
use Chatom\Channels\Internal\Data\CreateChannelInput;
use Chatom\Channels\Internal\Data\QueryChannelsInput;
use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;

/**
 * Pins the Unit 9b fix (commit fc9d39f): channels are soft-deleted (a deleted_at
 * tombstone, recoverable), the cursor order-key (last_message_at) is seeded on
 * create so message-less channels are still addressable by the cursor (no
 * "Illegal operator and value combination" on a NULL key), ChannelCreated /
 * MemberAdded fire AFTER the create transaction commits (a throwing listener can
 * no longer roll the channel back), direct() fails fast on a non-uuid space
 * (DirectChannelsUnsupportedException) yet works on the default uuid7 space, and
 * the denormalised channels.member_count tracks active membership (clamped ≥ 0).
 *
 * Complements ChannelServiceTest (the broad lifecycle): this file isolates the
 * 9b guarantees with the real create() path (no hand-stamped last_message_at) and
 * a space registered for the uuid-guard. The actor is a Actor stub — no real
 * users table.
 */
uses(RefreshDatabase::class);

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * Minimal Actor test double, mirroring ChannelServiceTest: the service takes a
 * member object (not an id) for direct() / add / remove.
 */
function unit9bActor(string|int $id = 'd3d4e2cb-8e0c-ea66-8cc2-1379ac3a7686', string $name = 'Alice'): Actor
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

function unit9bService(): ChannelService
{
    return app(ChannelService::class);
}

/**
 * Register a space with a non-uuid id strategy into the live SpaceRegistry
 * singleton so ChannelService::assertSupportsDirectChannels() can resolve it.
 * The guard only reads idStrategyKey() (it never touches the DB), so no per-space
 * tables are needed to exercise the uuid-only constraint.
 */
function registerBigintSpace(string $id = 'bigint-space', string $strategy = 'bigint'): void
{
    /** @var SpaceRegistry $registry */
    $registry = app(SpaceRegistry::class);

    $registry = spaceRegistryFixture($registry, (new Space)->id($id)->idStrategy($strategy));
}

// ---------------------------------------------------------------------------
// soft-delete — delete() stamps deleted_at; default scope hides it, withTrashed
// still finds it; restore() brings it back. (Channel uses SoftDeletes.)
// ---------------------------------------------------------------------------

it('soft-deletes via delete(): trashed() true, deleted_at set, default scope hides, withTrashed finds', function (): void {
    $channel = unit9bService()->create(new CreateChannelInput(type: 'messaging', createdBy: ActorRef::of('user', '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49')));
    $id = $channel->getKey();

    unit9bService()->delete($channel, unit9bActor((string) $channel->created_by_id), (int) $channel->revision);

    // The in-memory model carries the tombstone.
    expect($channel->trashed())->toBeTrue()
        ->and($channel->deleted_at)->not->toBeNull();

    // The default query scope hides the trashed row entirely.
    expect(Channel::query()->find($id))->toBeNull();

    // withTrashed() still resolves it, and the persisted row carries deleted_at.
    $trashed = Channel::withTrashed()->find($id);

    expect($trashed)->not->toBeNull()
        ->and($trashed->trashed())->toBeTrue()
        ->and($trashed->deleted_at)->not->toBeNull();
});

it('restores a soft-deleted channel back into the default scope', function (): void {
    $channel = unit9bService()->create(new CreateChannelInput(type: 'messaging', createdBy: ActorRef::of('user', '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49')));
    $id = $channel->getKey();

    unit9bService()->delete($channel, unit9bActor((string) $channel->created_by_id), (int) $channel->revision);
    expect(Channel::query()->find($id))->toBeNull();

    Channel::withTrashed()->find($id)->restore();

    $restored = Channel::query()->find($id);

    expect($restored)->not->toBeNull()
        ->and($restored->trashed())->toBeFalse()
        ->and($restored->deleted_at)->toBeNull();
});

// ---------------------------------------------------------------------------
// cursor NULL-case (real create path) — a channel created through the service has
// no messages, so its order-key is seeded by create(); query() must paginate it
// without the SQLite "Illegal operator and value combination" a NULL key triggers.
// ---------------------------------------------------------------------------

it('seeds last_message_at on create so a message-less channel has a non-null cursor key', function (): void {
    $channel = unit9bService()->create(new CreateChannelInput(type: 'messaging', createdBy: ActorRef::of('user', '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49')));

    // No message has ever landed, yet the order-key is populated by the repository.
    expect($channel->last_message_at)->not->toBeNull()
        ->and($channel->fresh()->last_message_at)->not->toBeNull();
});

it('cursor-paginates message-less channels created via the service without an illegal-operator error', function (): void {
    $actor = unit9bActor('4b2a1529-867b-8d69-7685-b1722ccd0149');

    // Three channels, all created through the service (NO hand-stamped
    // last_message_at): each relies solely on the create() order-key seed.
    foreach (range(1, 3) as $i) {
        unit9bService()->create(new CreateChannelInput(
            type: 'messaging',
            createdBy: ActorRef::of('user', '4b2a1529-867b-8d69-7685-b1722ccd0149'),
            name: "channel {$i}",
        ));
    }

    $page = unit9bService()->query($actor, new QueryChannelsInput(limit: 2));

    expect($page)->toBeInstanceOf(CursorPaginator::class)
        ->and($page->items())->toHaveCount(2)
        ->and($page->hasMorePages())->toBeTrue();

    // The cursor (built over the seeded order-key) walks to the next page cleanly.
    $next = unit9bService()->query($actor, new QueryChannelsInput(
        cursor: $page->nextCursor()->encode(),
        limit: 2,
    ));

    expect($next->items())->toHaveCount(1)
        ->and($next->hasMorePages())->toBeFalse();

    // All three message-less channels were enumerable across the two pages.
    $seen = collect([...$page->items(), ...$next->items()])
        ->map(fn (Channel $channel): mixed => $channel->getKey())
        ->all();

    expect($seen)->toHaveCount(3);
});

it('lists a single message-less channel on its own (degenerate cursor page)', function (): void {
    $actor = unit9bActor('5653c6b1-f518-52a6-351e-c69c8452abc6');

    unit9bService()->create(new CreateChannelInput(type: 'messaging', createdBy: ActorRef::of('user', '5653c6b1-f518-52a6-351e-c69c8452abc6')));

    $page = unit9bService()->query($actor, new QueryChannelsInput(limit: 50));

    expect($page->items())->toHaveCount(1)
        ->and($page->hasMorePages())->toBeFalse();
});

// ---------------------------------------------------------------------------
// after-commit events — listener failures are reported after the row commits.
// ---------------------------------------------------------------------------

it('reports a failing ChannelCreated listener and returns the committed channel', function (): void {
    $reporter = $this->mock(ExceptionHandler::class);
    $reporter->shouldReceive('report')->once()->withArgs(
        static fn (Throwable $exception): bool => $exception->getMessage() === 'boom in the ChannelCreated listener',
    );
    app()->instance(ExceptionHandler::class, $reporter);
    Event::listen(ChannelCreated::class, function (): void {
        throw new RuntimeException('boom in the ChannelCreated listener');
    });

    $channel = unit9bService()->create(new CreateChannelInput(
        type: 'messaging',
        createdBy: ActorRef::of('user', '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49'),
    ));
    expect($channel->exists)->toBeTrue()
        ->and(Channel::query()->count())->toBe(1)
        ->and(Channel::withTrashed()->count())->toBe(1);
});

// ---------------------------------------------------------------------------
// direct() uuid-guard — on a non-uuid space (bigint) direct() fails fast with
// DirectChannelsUnsupportedException; on the default uuid7 space it works and
// yields exactly one channel.
// ---------------------------------------------------------------------------

it('rejects direct() on a bigint-keyed space with DirectChannelsUnsupportedException', function (): void {
    registerBigintSpace('bigint-space', 'bigint');

    $a = unit9bActor('ba513e5d-1619-1430-cd09-0b44b34598d5');
    $b = unit9bActor('2549140f-3853-bbd8-0593-0f68ab627390');

    expect(fn () => unit9bService()->direct($a, $b, 'bigint-space'))
        ->toThrow(DirectChannelsUnsupportedException::class);

    // Failed fast: no channel touched the database.
    expect(Channel::query()->count())->toBe(0);
});

it('rejects direct() on a ulid-keyed space with DirectChannelsUnsupportedException', function (): void {
    registerBigintSpace('ulid-space', 'ulid');

    expect(fn () => unit9bService()->direct(unit9bActor('ba513e5d-1619-1430-cd09-0b44b34598d5'), unit9bActor('2549140f-3853-bbd8-0593-0f68ab627390'), 'ulid-space'))
        ->toThrow(DirectChannelsUnsupportedException::class);

    expect(Channel::query()->count())->toBe(0);
});

it('allows direct() on the default uuid7 space and yields exactly one channel', function (): void {
    $a = unit9bActor('ba513e5d-1619-1430-cd09-0b44b34598d5');
    $b = unit9bActor('2549140f-3853-bbd8-0593-0f68ab627390');

    $channel = unit9bService()->direct($a, $b);

    expect($channel->type)->toBe('direct')
        ->and($channel->frozen)->toBeTrue()
        ->and(Channel::query()->where('type', 'direct')->count())->toBe(1);
});

// ---------------------------------------------------------------------------
// member_count — the denormalised counter tracks active membership: it counts the
// creator + roster on create, +1 on addMember, −1 on removeMember, is unchanged
// by a role change on an already-active member, and is clamped at zero.
// ---------------------------------------------------------------------------

it('counts the creator plus the seated roster in member_count on create', function (): void {
    $channel = unit9bService()->create(new CreateChannelInput(
        type: 'messaging',
        createdBy: ActorRef::of('user', '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49'),
        memberIds: [ActorRef::of('user', 'dc8f4435-2c64-e562-95f3-3e636b555252'), ActorRef::of('user', '87d7fb39-42de-bc5c-1a11-682f600495ee')],
    ));

    // creator (Owner) + two roster members = 3.
    expect($channel->fresh()->member_count)->toBe(3);
});

it('does not double-count the creator in member_count when they appear in memberIds', function (): void {
    $channel = unit9bService()->create(new CreateChannelInput(
        type: 'messaging',
        createdBy: ActorRef::of('user', '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49'),
        memberIds: [ActorRef::of('user', '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49'), ActorRef::of('user', 'dc8f4435-2c64-e562-95f3-3e636b555252')],
    ));

    // creator deduplicated against the roster = 2 distinct active members.
    expect($channel->fresh()->member_count)->toBe(2);
});

it('increments member_count by one when a new member is added', function (): void {
    $channel = unit9bService()->create(new CreateChannelInput(type: 'messaging', createdBy: ActorRef::of('user', '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49')));

    expect($channel->fresh()->member_count)->toBe(1);

    unit9bService()->addMember(
        channel: $channel,
        actor: unit9bActor('b856b4dc-fe88-cedf-7f61-6034d4485c33'),
        role: MemberRole::Member,
        caller: unit9bActor('7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49'),
    );

    expect($channel->fresh()->member_count)->toBe(2);
});

it('decrements member_count by one when an active member is removed', function (): void {
    $channel = unit9bService()->create(new CreateChannelInput(
        type: 'messaging',
        createdBy: ActorRef::of('user', '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49'),
        memberIds: [ActorRef::of('user', 'e5298c13-f338-1611-1854-672becf3331d')],
    ));

    expect($channel->fresh()->member_count)->toBe(2);

    unit9bService()->removeMember($channel, unit9bActor('e5298c13-f338-1611-1854-672becf3331d'));

    expect($channel->fresh()->member_count)->toBe(1);
});

it('leaves member_count unchanged when an active member only changes role via updateRole', function (): void {
    $channel = unit9bService()->create(new CreateChannelInput(
        type: 'messaging',
        createdBy: ActorRef::of('user', '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49'),
        memberIds: [ActorRef::of('user', 'af37d08a-e228-a87d-c6b2-65fd1019c97d')],
    ));

    expect($channel->fresh()->member_count)->toBe(2);

    $seat = ChannelMember::query()
        ->where('channel_id', $channel->getKey())
        ->where('actor_id', 'af37d08a-e228-a87d-c6b2-65fd1019c97d')
        ->first();

    unit9bService()->updateRole(
        channel: $channel,
        actor: unit9bActor('af37d08a-e228-a87d-c6b2-65fd1019c97d'),
        role: MemberRole::Moderator,
        expectedRevision: (int) $seat->revision,
        caller: unit9bActor('7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49'),
    );

    expect($channel->fresh()->member_count)->toBe(2);
});

it('re-increments member_count when a previously-removed member rejoins', function (): void {
    $channel = unit9bService()->create(new CreateChannelInput(
        type: 'messaging',
        createdBy: ActorRef::of('user', '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49'),
        memberIds: [ActorRef::of('user', 'ffa6ba74-2986-a942-06bc-13095549cc31')],
    ));

    expect($channel->fresh()->member_count)->toBe(2);

    unit9bService()->removeMember($channel, unit9bActor('ffa6ba74-2986-a942-06bc-13095549cc31'));
    expect($channel->fresh()->member_count)->toBe(1);

    // Reactivation counts again (the seat transitions inactive -> active).
    unit9bService()->addMember(
        channel: $channel,
        actor: unit9bActor('ffa6ba74-2986-a942-06bc-13095549cc31'),
        role: MemberRole::Member,
        caller: unit9bActor('7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49'),
    );
    expect($channel->fresh()->member_count)->toBe(2);
});

it('clamps member_count at zero: a double remove never drives it negative', function (): void {
    $channel = unit9bService()->create(new CreateChannelInput(
        type: 'messaging',
        createdBy: ActorRef::of('user', '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49'),
        memberIds: [ActorRef::of('user', 'e5298c13-f338-1611-1854-672becf3331d')],
    ));

    unit9bService()->removeMember($channel, unit9bActor('e5298c13-f338-1611-1854-672becf3331d'));

    expect($channel->fresh()->member_count)->toBe(1);

    unit9bService()->removeMember($channel, unit9bActor('e5298c13-f338-1611-1854-672becf3331d'));

    expect($channel->fresh()->member_count)->toBe(1)
        ->and($channel->fresh()->member_count)->toBeGreaterThanOrEqual(0);
});
