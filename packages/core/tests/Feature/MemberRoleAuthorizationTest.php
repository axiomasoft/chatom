<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Authorization\Policies\ChannelPolicy;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Channels\Internal\Data\CreateChannelInput;
use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

/**
 * Role changes follow owner > moderator > member > guest: nobody raises its own role, a non-owner never acts on
 * an owner, and the self check compares actor type and id.
 */
uses(RefreshDatabase::class);

const ROLE_OWNER = '0199a000-0000-7000-8000-000000000001';
const ROLE_MODERATOR = '0199a000-0000-7000-8000-000000000002';
const ROLE_MEMBER = '0199a000-0000-7000-8000-000000000003';
const ROLE_OTHER = '0199a000-0000-7000-8000-000000000004';

function roleActor(string $id): Actor
{
    return new class($id) implements Actor
    {
        public function __construct(private readonly string $id) {}

        public function getChatomId(): string
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return 'Actor';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

/** A channel of the given type with an owner, a moderator and two members. */
function roleChannel(string $type): Channel
{
    $service = app(ChannelService::class);
    $channel = $service->create(new CreateChannelInput(
        type: $type,
        createdBy: ActorRef::of('user', ROLE_OWNER),
        memberIds: [ActorRef::of('user', ROLE_MODERATOR), ActorRef::of('user', ROLE_MEMBER), ActorRef::of('user', ROLE_OTHER)],
    ));
    $service->updateRole(channel: $channel, actor: roleActor(ROLE_MODERATOR), role: MemberRole::Moderator, expectedRevision: memberRevision($channel, ROLE_MODERATOR), caller: roleActor(ROLE_OWNER));

    return $channel;
}

function memberRevision(Channel $channel, string $actor): int
{
    return ChannelMember::query()->where('channel_id', $channel->getKey())->where('actor_id', $actor)->value('revision');
}

function roleChangeAs(Channel $channel, string $caller, string $target, MemberRole $role): MemberRole
{
    return app(ChannelService::class)
        ->updateRole(channel: $channel, actor: roleActor($target), role: $role, expectedRevision: memberRevision($channel, $target), caller: roleActor($caller))
        ->channel_role;
}

it('denies a member raising its own role', function (string $type, MemberRole $role): void {
    expect(fn () => roleChangeAs(roleChannel($type), ROLE_MEMBER, ROLE_MEMBER, $role))->toThrow(ActionNotAllowedException::class);
})->with(['messaging', 'team', 'support'])->with([MemberRole::Moderator, MemberRole::Owner]);

it('never grants owner rights through a similar actor identity', function (string $alias): void {
    $service = app(ChannelService::class);
    $channel = $service->create(new CreateChannelInput(
        type: 'messaging',
        createdBy: ActorRef::of('user', 'Alice'),
        memberIds: [ActorRef::of('user', ROLE_MEMBER)],
    ));

    expect(app(Authorizer::class)->can(
        actor: ActorRef::of('user', $alias),
        action: ChannelAction::UpdateChannel,
        channel: ChannelId::from((string) $channel->getKey()),
    ))->toBeFalse();

    expect(fn () => $service->updateRole(
        channel: $channel,
        actor: roleActor(ROLE_MEMBER),
        role: MemberRole::Owner,
        expectedRevision: 1,
        caller: roleActor($alias),
    ))->toThrow(ActionNotAllowedException::class);

    expect(ChannelMember::query()->where('channel_id', $channel->getKey())->where('actor_id', ROLE_MEMBER)->value('channel_role'))
        ->toBe(MemberRole::Member);
})->with(['alice', 'ALICE', 'Álice', 'Alice ']);

it('keeps case, accent and space distinct actor seats in the same channel', function (): void {
    $channel = app(ChannelService::class)->create(new CreateChannelInput(
        type: 'messaging',
        createdBy: ActorRef::of('user', 'Alice'),
        memberIds: [ActorRef::of('user', 'alice'), ActorRef::of('user', 'Álice'), ActorRef::of('user', 'Alice ')],
    ));

    $ids = ChannelMember::query()->where('channel_id', $channel->getKey())->pluck('actor_id')->all();
    sort($ids);

    expect($channel->member_count)->toBe(4)
        ->and($ids)->toBe(['Alice', 'Alice ', 'alice', 'Álice']);
});

it('denies a moderator raising itself to owner', function (string $type): void {
    expect(fn () => roleChangeAs(roleChannel($type), ROLE_MODERATOR, ROLE_MODERATOR, MemberRole::Owner))->toThrow(ActionNotAllowedException::class);
})->with(['messaging', 'team', 'support']);

it('lets a member lower its own role', function (string $type): void {
    expect(roleChangeAs(roleChannel($type), ROLE_MEMBER, ROLE_MEMBER, MemberRole::Guest))->toBe(MemberRole::Guest);
})->with(['messaging', 'team', 'support']);

it('denies a plain member changing anyone else, even with the AddMembers grant of team channels', function (string $type, string $target): void {
    expect(fn () => roleChangeAs(roleChannel($type), ROLE_MEMBER, $target, MemberRole::Guest))->toThrow(ActionNotAllowedException::class);
})->with(['messaging', 'team', 'support'])->with([ROLE_OWNER, ROLE_MODERATOR, ROLE_OTHER]);

it('denies a moderator demoting the owner or promoting past its own rank', function (): void {
    $channel = roleChannel('team');

    expect(fn () => roleChangeAs($channel, ROLE_MODERATOR, ROLE_OWNER, MemberRole::Member))->toThrow(ActionNotAllowedException::class)
        ->and(fn () => roleChangeAs($channel, ROLE_MODERATOR, ROLE_OTHER, MemberRole::Owner))->toThrow(ActionNotAllowedException::class);
});

it('lets a team moderator promote a member up to its own rank', function (): void {
    expect(roleChangeAs(roleChannel('team'), ROLE_MODERATOR, ROLE_OTHER, MemberRole::Moderator))->toBe(MemberRole::Moderator);
});

it('lets the owner change any role', function (string $type): void {
    $channel = roleChannel($type);

    expect(roleChangeAs($channel, ROLE_OWNER, ROLE_OTHER, MemberRole::Owner))->toBe(MemberRole::Owner)
        ->and(roleChangeAs($channel, ROLE_OWNER, ROLE_MODERATOR, MemberRole::Guest))->toBe(MemberRole::Guest);
})->with(['messaging', 'team', 'support']);

it('denies a moderator removing or muting the owner', function (): void {
    $channel = roleChannel('team');
    $service = app(ChannelService::class);

    expect(fn () => $service->removeMember($channel, roleActor(ROLE_OWNER), caller: roleActor(ROLE_MODERATOR)))->toThrow(ActionNotAllowedException::class)
        ->and(fn () => $service->mute($channel, roleActor(ROLE_OWNER), now()->addHour(), caller: roleActor(ROLE_MODERATOR)))->toThrow(ActionNotAllowedException::class);
});

it('denies a moderator removing or muting a peer moderator and lets it act on a member', function (string $type): void {
    $channel = roleChannel($type);
    roleChangeAs($channel, ROLE_OWNER, ROLE_OTHER, MemberRole::Moderator);
    $service = app(ChannelService::class);

    expect(fn () => $service->removeMember($channel, roleActor(ROLE_OTHER), caller: roleActor(ROLE_MODERATOR)))->toThrow(ActionNotAllowedException::class)
        ->and(fn () => $service->mute($channel, roleActor(ROLE_OTHER), now()->addHour(), caller: roleActor(ROLE_MODERATOR)))->toThrow(ActionNotAllowedException::class);

    $service->mute($channel, roleActor(ROLE_MEMBER), now()->addHour(), caller: roleActor(ROLE_MODERATOR));
    $service->removeMember($channel, roleActor(ROLE_MEMBER), caller: roleActor(ROLE_MODERATOR));

    expect(ChannelMember::query()->where('channel_id', $channel->getKey())->where('actor_id', ROLE_MEMBER)->whereNull('left_at')->exists())->toBeFalse();
})->with(['messaging', 'team', 'support']);

it('treats an actor of another type with the same id as someone else', function (): void {
    $channel = roleChannel('team');
    $bot = new class(ROLE_OTHER) implements Actor
    {
        public function __construct(private readonly string $id) {}

        public function getChatomId(): string
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return 'Bot';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
    $inner = app(ActorDirectory::class);
    app()->instance(ActorDirectory::class, new readonly class($inner, $bot::class) implements ActorDirectory
    {
        public function __construct(private ActorDirectory $inner, private string $botClass) {}

        public function resolve(ActorRef $ref): Actor
        {
            return $this->inner->resolve($ref);
        }

        public function resolveMany(array $refs): array
        {
            return $this->inner->resolveMany($refs);
        }

        public function refOf(Actor $actor): ActorRef
        {
            return $actor instanceof $this->botClass ? ActorRef::of('bot', $actor->getChatomId()) : $this->inner->refOf($actor);
        }

        public function kindOf(ActorRef $ref): ActorKind
        {
            return $this->inner->kindOf($ref);
        }

        public function authenticate(Request $request): ?ActorRef
        {
            return $this->inner->authenticate($request);
        }
    });
    app()->forgetInstance(ChannelPolicy::class);

    expect(app(ChannelPolicy::class)->removeMember($bot, $channel, roleActor(ROLE_OTHER)))->toBeFalse()
        ->and(app(ChannelPolicy::class)->changeMemberRole($bot, $channel, roleActor(ROLE_OTHER), MemberRole::Guest))->toBeFalse()
        ->and(app(ChannelPolicy::class)->removeMember(roleActor(ROLE_OTHER), $channel, roleActor(ROLE_OTHER)))->toBeTrue();
});

const ROLE_NEWCOMER = '0199a000-0000-7000-8000-000000000005';

function addAs(Channel $channel, string $caller, MemberRole $role): MemberRole
{
    return app(ChannelService::class)->addMember(channel: $channel, actor: roleActor(ROLE_NEWCOMER), role: $role, caller: roleActor($caller))->channel_role;
}

it('lets a member with the AddMembers grant seat a member or guest, not a privileged role', function (MemberRole $role): void {
    // The team preset grants members AddMembers: the grant must not double as a way to mint moderators or owners.
    expect(addAs(roleChannel('team'), ROLE_MEMBER, MemberRole::Member))->toBe(MemberRole::Member)
        ->and(fn () => addAs(roleChannel('team'), ROLE_MEMBER, $role))->toThrow(ActionNotAllowedException::class);
})->with([MemberRole::Moderator, MemberRole::Owner]);

it('lets a moderator seat up to its own rank and only an owner seat an owner', function (string $type): void {
    expect(addAs(roleChannel($type), ROLE_MODERATOR, MemberRole::Moderator))->toBe(MemberRole::Moderator)
        ->and(fn () => addAs(roleChannel($type), ROLE_MODERATOR, MemberRole::Owner))->toThrow(ActionNotAllowedException::class)
        ->and(addAs(roleChannel($type), ROLE_OWNER, MemberRole::Owner))->toBe(MemberRole::Owner);
})->with(['team']); // the only preset that grants moderators AddMembers
