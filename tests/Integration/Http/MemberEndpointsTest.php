<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Channels\Internal\Data\CreateChannelInput;
use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Models\ChannelMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

/*
 * REST member endpoints against a provider that, like the bundled Eloquent user
 * provider, only recognizes its own actor class. A request-built id adapter is
 * not such an actor, so the endpoints must resolve members through the provider.
 */
uses(RefreshDatabase::class);

const MEMBER_ENDPOINT_OWNER = '0f6c3e1a-3b1d-4c55-9c84-2f1e8d7a0001';
const MEMBER_ENDPOINT_GUEST = '0f6c3e1a-3b1d-4c55-9c84-2f1e8d7a0002';
const MEMBER_ENDPOINT_OUTSIDER = '0f6c3e1a-3b1d-4c55-9c84-2f1e8d7a0003';
// A bot with the same id as the guest: one id, two actor types.
const MEMBER_ENDPOINT_BOT = MEMBER_ENDPOINT_GUEST;

final readonly class MemberEndpointUser implements Actor
{
    public function __construct(private string $id) {}

    public function getChatomId(): string
    {
        return $this->id;
    }

    public function getChatomName(): string
    {
        return $this->id;
    }

    public function getChatomAvatar(): ?string
    {
        return null;
    }
}

final readonly class MemberEndpointUserProvider implements ActorProvider
{
    private const array KNOWN = [MEMBER_ENDPOINT_OWNER, MEMBER_ENDPOINT_GUEST, MEMBER_ENDPOINT_OUTSIDER];

    public function type(): string
    {
        return 'user';
    }

    public function kind(): ActorKind
    {
        return ActorKind::Human;
    }

    public function resolveMany(array $ids): array
    {
        $resolved = [];
        foreach (array_intersect($ids, self::KNOWN) as $id) {
            $resolved[$id] = new MemberEndpointUser($id);
        }

        return $resolved;
    }

    public function recognizes(Actor $actor): bool
    {
        return $actor instanceof MemberEndpointUser;
    }

    public function fromRequest(Request $request): ?Actor
    {
        $id = $request->header('X-Chatom-Actor');

        return is_string($id) && in_array($id, self::KNOWN, true) ? new MemberEndpointUser($id) : null;
    }
}

final readonly class MemberEndpointBot implements Actor
{
    public function __construct(private string $id) {}

    public function getChatomId(): string
    {
        return $this->id;
    }

    public function getChatomName(): string
    {
        return 'bot '.$this->id;
    }

    public function getChatomAvatar(): ?string
    {
        return null;
    }
}

final readonly class MemberEndpointBotProvider implements ActorProvider
{
    public function type(): string
    {
        return 'bot';
    }

    public function kind(): ActorKind
    {
        return ActorKind::Agent;
    }

    public function resolveMany(array $ids): array
    {
        $resolved = [];
        foreach (array_intersect($ids, [MEMBER_ENDPOINT_BOT]) as $id) {
            $resolved[$id] = new MemberEndpointBot($id);
        }

        return $resolved;
    }

    public function recognizes(Actor $actor): bool
    {
        return $actor instanceof MemberEndpointBot;
    }

    public function fromRequest(Request $request): ?Actor
    {
        return null;
    }
}

beforeEach(function (): void {
    ChatomConfig::set('chatom.actors.providers', [MemberEndpointUserProvider::class, MemberEndpointBotProvider::class]);
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

function memberEndpointChannel(): string
{
    $channel = app(ChannelService::class)->create(new CreateChannelInput(
        type: 'messaging',
        createdBy: ActorRef::of('user', MEMBER_ENDPOINT_OWNER),
        name: 'members-rest',
    ));

    return (string) $channel->getKey();
}

it('adds a member through REST with a provider that recognizes only its own actors', function (): void {
    $channel = memberEndpointChannel();

    $this->postJson(
        route('chatom.channels.members.store', ['channel' => $channel]),
        ['user_id' => MEMBER_ENDPOINT_GUEST, 'role' => 'member'],
        ['X-Chatom-Actor' => MEMBER_ENDPOINT_OWNER],
    )->assertCreated()
        ->assertJsonPath('data.member', ['type' => 'user', 'id' => MEMBER_ENDPOINT_GUEST])
        ->assertJsonPath('data.role', 'member');

    expect(ChannelMember::query()->where('channel_id', $channel)->where('actor_id', MEMBER_ENDPOINT_GUEST)->whereNull('left_at')->exists())->toBeTrue();
});

it('removes a member through REST with a provider that recognizes only its own actors', function (): void {
    $channel = memberEndpointChannel();
    $headers = ['X-Chatom-Actor' => MEMBER_ENDPOINT_OWNER];
    $this->postJson(route('chatom.channels.members.store', ['channel' => $channel]), ['user_id' => MEMBER_ENDPOINT_GUEST], $headers)->assertCreated();

    $this->deleteJson(route('chatom.channels.members.destroy', ['channel' => $channel, 'member' => MEMBER_ENDPOINT_GUEST]), [], $headers)
        ->assertNoContent();

    expect(ChannelMember::query()->where('channel_id', $channel)->where('actor_id', MEMBER_ENDPOINT_GUEST)->whereNull('left_at')->exists())->toBeFalse();
});

it('answers 404 actor_not_found for an id no provider knows', function (): void {
    $channel = memberEndpointChannel();

    $this->postJson(
        route('chatom.channels.members.store', ['channel' => $channel]),
        ['user_id' => 'nobody'],
        ['X-Chatom-Actor' => MEMBER_ENDPOINT_OWNER],
    )->assertNotFound()->assertJsonPath('code', 'actor_not_found');
});

it('answers 404 to a caller outside the private channel before the target id is looked up', function (): void {
    $channel = memberEndpointChannel();

    foreach ([MEMBER_ENDPOINT_GUEST, 'nobody'] as $target) {
        $this->postJson(
            route('chatom.channels.members.store', ['channel' => $channel]),
            ['user_id' => $target],
            ['X-Chatom-Actor' => MEMBER_ENDPOINT_OUTSIDER],
        )->assertNotFound()->assertJsonPath('code', 'channel_not_found');

        $this->deleteJson(
            route('chatom.channels.members.destroy', ['channel' => $channel, 'member' => $target]),
            [],
            ['X-Chatom-Actor' => MEMBER_ENDPOINT_OUTSIDER],
        )->assertNotFound()->assertJsonPath('code', 'channel_not_found');
    }
});

it('adds a member by ActorRef and keeps one id of two actor types apart', function (): void {
    $channel = memberEndpointChannel();
    $headers = ['X-Chatom-Actor' => MEMBER_ENDPOINT_OWNER];

    $this->postJson(route('chatom.channels.members.store', ['channel' => $channel]), ['member' => ['type' => 'bot', 'id' => MEMBER_ENDPOINT_BOT]], $headers)
        ->assertCreated()
        ->assertJsonPath('data.member', ['type' => 'bot', 'id' => MEMBER_ENDPOINT_BOT]);
    $this->postJson(route('chatom.channels.members.store', ['channel' => $channel]), ['user_id' => MEMBER_ENDPOINT_GUEST], $headers)
        ->assertCreated()
        ->assertJsonPath('data.member', ['type' => 'user', 'id' => MEMBER_ENDPOINT_GUEST]);

    expect(ChannelMember::query()->where('channel_id', $channel)->where('actor_id', MEMBER_ENDPOINT_GUEST)->pluck('actor_type')->sort()->values()->all())->toBe(['bot', 'user']);

    // The path names the member by `type:id`; a bare id is the shorthand of the default type `user`.
    $this->deleteJson(route('chatom.channels.members.destroy', ['channel' => $channel, 'member' => 'bot:'.MEMBER_ENDPOINT_BOT]), [], $headers)->assertNoContent();

    expect(ChannelMember::query()->where('channel_id', $channel)->where('actor_id', MEMBER_ENDPOINT_GUEST)->whereNull('left_at')->pluck('actor_type')->all())->toBe(['user']);
});

it('refuses a member target that names the actor twice or not well', function (array $body): void {
    $channel = memberEndpointChannel();

    $this->postJson(route('chatom.channels.members.store', ['channel' => $channel]), $body, ['X-Chatom-Actor' => MEMBER_ENDPOINT_OWNER])
        ->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed');
})->with([
    'both shorthand and ActorRef' => [['user_id' => MEMBER_ENDPOINT_GUEST, 'member' => ['type' => 'user', 'id' => MEMBER_ENDPOINT_GUEST]]],
    'neither' => [['role' => 'member']],
    'no id' => [['member' => ['type' => 'bot']]],
    'no type' => [['member' => ['id' => MEMBER_ENDPOINT_BOT]]],
    'malformed type' => [['member' => ['type' => 'Bot!', 'id' => MEMBER_ENDPOINT_BOT]]],
    'unknown field of the ref' => [['member' => ['type' => 'bot', 'id' => MEMBER_ENDPOINT_BOT, 'name' => 'x']]],
]);

it('seats the ActorRef members of a new channel besides the shorthand ids', function (): void {
    $headers = ['X-Chatom-Actor' => MEMBER_ENDPOINT_OWNER];

    $channel = $this->postJson(route('chatom.channels.store'), [
        'type' => 'messaging',
        'members' => [['type' => 'bot', 'id' => MEMBER_ENDPOINT_BOT]],
        'member_ids' => [MEMBER_ENDPOINT_GUEST],
    ], $headers)->assertCreated()->json('data.id');

    expect(ChannelMember::query()->where('channel_id', $channel)->get()->map(static fn (ChannelMember $member): string => $member->actor_type.':'.$member->actor_id)->sort()->values()->all())
        ->toBe(['bot:'.MEMBER_ENDPOINT_BOT, 'user:'.MEMBER_ENDPOINT_OWNER, 'user:'.MEMBER_ENDPOINT_GUEST]);
});
