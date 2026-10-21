<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Authorization\Internal\Policies\MessagePolicy;
use Chatom\Authorization\Policies\ChannelPolicy;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Mentions\Models\Mention;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Internal\DefaultSpaceProvider;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

/**
 * Proves the per-space policy override (Pb) really changes the authorization
 * outcome on the live HTTP path, not just at resolver level: a space that swaps in
 * a custom ChannelPolicy/MessagePolicy flips the decision against the default for
 * the SAME actor and route, while the default space keeps the baseline behaviour
 * (parity). One fixture reuses parent:: to lock the extend-and-reuse contract.
 *
 * The custom spaces carry no table prefix, so they resolve to the default chatom_*
 * schema RefreshDatabase already built; the model's persisted `space` discriminator
 * selects the space inside SpacePolicyResolver, and the matching ?space= request
 * input keeps the controller's space-aware lookups on the same schema.
 */
uses(RefreshDatabase::class);

// ---------------------------------------------------------------------------
// Actor wiring — a header-driven ActorProvider bound via config
// ---------------------------------------------------------------------------

function overrideActor(string|int $id): Actor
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

            return $id === null || $id === '' ? null : overrideActor($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return overrideActor($id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

/**
 * The JSON request headers for acting as a given actor identifier.
 *
 * @return array<string, string>
 */
function overrideHeaders(string|int $actorId): array
{
    return ['X-Chatom-Actor' => (string) $actorId];
}

function overrideUrl(string $name, array $parameters = []): string
{
    return route('chatom.'.$name, $parameters);
}

/**
 * Register a fresh SpaceRegistry with the default space plus the given custom
 * space(s) as the container singleton every resolver reads from.
 */
function registerOverrideSpaces(Space ...$spaces): void
{
    $registry = new SpaceRegistry;
    $registry = spaceRegistryFixture($registry, (new DefaultSpaceProvider)->space(new Space));

    foreach ($spaces as $space) {
        $registry = spaceRegistryFixture($registry, $space);
    }

    app()->instance(SpaceRegistry::class, $registry);
}

/**
 * A persisted channel on the given space with the actor seated as a plain Member
 * (the default ChannelPolicy::view would PASS for them). The per-space channel model
 * class makes SpacePolicyResolver select the matching space.
 */
function channelOnSpaceWithMember(string|int $actorId, string $space): Channel
{
    $model = match ($space) {
        'locked' => OverrideLockedChannel::class,
        'open' => OverrideOpenChannel::class,
        'strict' => OverrideStrictChannel::class,
        default => Channel::class,
    };
    $channel = $model::query()->create([
        'type' => 'messaging',
        'name' => 'channel',
        'created_by_type' => 'user', 'created_by_id' => 'c1acd519-2d4c-7b0f-b3fd-bf11e1a0542b',
    ]);

    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => $actorId,
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    return $channel;
}

// ===========================================================================
// Custom policy fixtures (readonly subclasses per PHP rules)
// ===========================================================================

/**
 * A channel policy that always DENIES view, flipping the default member-passes
 * decision to a 404 (an invisible channel answers like a missing one).
 */

/**
 * A channel policy that always ALLOWS view, flipping the default non-member-denied
 * decision to a 200.
 */

/**
 * A message policy that reuses the default decision via parent:: and then ANDs an
 * extra (here always-false) guard — locking the extend-and-reuse contract while
 * flipping the rightful owner's edit to a 403.
 */

// ===========================================================================
// A. Channel-level flip — override DENIES where the default would allow
// ===========================================================================

it('404s a member viewing a channel on a space whose ChannelPolicy denies view', function (): void {
    registerOverrideSpaces(
        (new Space)->id('locked')->tablePrefix('chatom')->channelType('messaging')
            ->models(['channel' => OverrideLockedChannel::class, 'message' => OverrideLockedMessage::class])
            ->policies(['channel' => AlwaysDenyChannelPolicy::class]),
    );

    $channel = channelOnSpaceWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148', space: 'locked');

    $this->getJson(
        overrideUrl('channels.show', ['channel' => $channel->getKey(), 'space' => 'locked']),
        overrideHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertStatus(404)
        ->assertJson(['code' => 'channel_not_found']);
});

it('hides a channel from its member through recovery, the channel list and the mentions inbox on a space whose ChannelPolicy denies view', function (): void {
    registerOverrideSpaces(
        (new Space)->id('locked')->tablePrefix('chatom')->channelType('messaging')
            ->models(['channel' => OverrideLockedChannel::class, 'message' => OverrideLockedMessage::class])
            ->policies(['channel' => AlwaysDenyChannelPolicy::class]),
    );
    $member = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $channel = channelOnSpaceWithMember($member, space: 'locked');
    $message = OverrideLockedMessage::query()->create([
        'channel_id' => $channel->getKey(), 'sender_type' => 'user', 'sender_id' => $member,
        'type' => MessageType::Regular, 'status' => MessageStatus::Sent, 'body' => 'hidden by policy',
    ]);
    Mention::query()->create(['message_id' => $message->getKey(), 'actor_type' => 'user', 'actor_id' => $member, 'created_at' => now()]);

    // The seat would admit a replace; the space policy hides the channel, so recovery answers as for a missing one.
    $this->getJson(overrideUrl('channels.recovery', ['channel' => $channel->getKey(), 'space' => 'locked']), overrideHeaders($member))
        ->assertOk()->assertJsonPath('disposition', 'clear')->assertJsonPath('reason', 'not_found')->assertJsonPath('messages', []);
    $this->getJson(overrideUrl('mentions.index', ['space' => 'locked']), overrideHeaders($member))
        ->assertOk()->assertJsonPath('data', []);
    $this->getJson(overrideUrl('channels.index', ['space' => 'locked']), overrideHeaders($member))
        ->assertOk()->assertJsonPath('data', [])->assertDontSee((string) $channel->getKey());
});

it('lets the same member view an equivalent channel on the default space (parity)', function (): void {
    // Same actor, same role, same type — but no override space, so the default
    // ChannelPolicy passes the member: a clean 200 proving the flip is the override.
    registerOverrideSpaces(
        (new Space)->id('locked')->tablePrefix('chatom')->channelType('messaging')
            ->models(['channel' => OverrideLockedChannel::class, 'message' => OverrideLockedMessage::class])
            ->policies(['channel' => AlwaysDenyChannelPolicy::class]),
    );

    $channel = channelOnSpaceWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148', space: 'default');

    $this->getJson(
        overrideUrl('channels.show', ['channel' => $channel->getKey()]),
        overrideHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertOk()
        ->assertJsonPath('data.id', (string) $channel->getKey());
});

// ===========================================================================
// B. Channel-level flip — override ALLOWS where the default would deny
// ===========================================================================

it('lets a non-member view a channel on a space whose ChannelPolicy allows view', function (): void {
    // The default ChannelPolicy hides the channel from a non-member (404); the override allows all,
    // so the very same request returns 200 — the opposite flip direction.
    registerOverrideSpaces(
        (new Space)->id('open')->tablePrefix('chatom')->channelType('messaging')
            ->models(['channel' => OverrideOpenChannel::class, 'message' => OverrideOpenMessage::class])
            ->policies(['channel' => AlwaysAllowChannelPolicy::class]),
    );

    $channel = Channel::query()->create([
        'type' => 'messaging',
        'name' => 'Open',
        'created_by_type' => 'user', 'created_by_id' => 'c1acd519-2d4c-7b0f-b3fd-bf11e1a0542b',
    ]);

    $this->getJson(
        overrideUrl('channels.show', ['channel' => $channel->getKey(), 'space' => 'open']),
        overrideHeaders('bed945e0-718a-8762-91b2-2dd13f70586a'),
    )->assertOk()
        ->assertJsonPath('data.id', (string) $channel->getKey());
});

it('404s the same non-member on an equivalent channel on the default space (parity)', function (): void {
    registerOverrideSpaces(
        (new Space)->id('open')->tablePrefix('chatom')->channelType('messaging')
            ->models(['channel' => OverrideOpenChannel::class, 'message' => OverrideOpenMessage::class])
            ->policies(['channel' => AlwaysAllowChannelPolicy::class]),
    );

    $channel = Channel::query()->create([
        'type' => 'messaging',
        'name' => 'Closed',
        'created_by_type' => 'user', 'created_by_id' => 'c1acd519-2d4c-7b0f-b3fd-bf11e1a0542b',
    ]);

    $this->getJson(
        overrideUrl('channels.show', ['channel' => $channel->getKey()]),
        overrideHeaders('bed945e0-718a-8762-91b2-2dd13f70586a'),
    )->assertStatus(404)
        ->assertJson(['code' => 'channel_not_found']);
});

// ===========================================================================
// C. Message-level flip — custom MessagePolicy reuses parent:: and tightens
// ===========================================================================

it('403s the owner editing their message on a space whose MessagePolicy tightens update', function (): void {
    registerOverrideSpaces(
        (new Space)->id('strict')->tablePrefix('chatom')->channelType('messaging')
            ->models(['channel' => OverrideStrictChannel::class, 'message' => OverrideStrictMessage::class])
            ->policies(['message' => TightenedMessagePolicy::class]),
    );

    $channel = channelOnSpaceWithMember('40e4f843-43db-52b4-6146-28f98abcc391', space: 'strict');

    $message = OverrideStrictMessage::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_type' => 'user', 'sender_id' => '40e4f843-43db-52b4-6146-28f98abcc391',
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
        'body' => 'mine to edit',
    ]);

    $this->patchJson(
        overrideUrl('messages.update', ['message' => $message->getKey(), 'space' => 'strict']),
        ['body' => 'edited', 'revision' => (int) $message->fresh()->revision],
        overrideHeaders('40e4f843-43db-52b4-6146-28f98abcc391'),
    )->assertStatus(403);

    // The body never changed: the override blocked the edit before it ran.
    expect($message->fresh()->body)->toBe('mine to edit');
});

it('lets the owner edit their message on the default space (parity)', function (): void {
    // Same owner, same grant — but the default MessagePolicy::update (own + grant)
    // passes, so the parent:: branch the override reuses is itself proven to allow.
    registerOverrideSpaces(
        (new Space)->id('strict')->tablePrefix('chatom')->channelType('messaging')
            ->models(['channel' => OverrideStrictChannel::class, 'message' => OverrideStrictMessage::class])
            ->policies(['message' => TightenedMessagePolicy::class]),
    );

    $channel = channelOnSpaceWithMember('40e4f843-43db-52b4-6146-28f98abcc391', space: 'default');

    $message = Message::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_type' => 'user', 'sender_id' => '40e4f843-43db-52b4-6146-28f98abcc391',
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
        'body' => 'mine to edit',
    ]);

    $this->patchJson(
        overrideUrl('messages.update', ['message' => $message->getKey()]),
        ['body' => 'edited', 'revision' => (int) $message->fresh()->revision],
        overrideHeaders('40e4f843-43db-52b4-6146-28f98abcc391'),
    )->assertOk()
        ->assertJsonPath('data.body', 'edited');

    expect($message->fresh()->body)->toBe('edited');
});
