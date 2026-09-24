<?php

declare(strict_types=1);

use Chatom\Contracts\Chatable;
use Chatom\Contracts\UserResolver;
use Chatom\Enums\Members\MemberRole;
use Chatom\Enums\Messages\MessageStatus;
use Chatom\Enums\Messages\MessageType;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Members\ChannelMember;
use Chatom\Models\Messages\Message;
use Chatom\Panels\DefaultChatPanel;
use Chatom\Panels\Panel;
use Chatom\Panels\PanelRegistry;
use Chatom\Policies\Channels\ChannelPolicy;
use Chatom\Policies\Messages\MessagePolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

/**
 * Proves the per-panel policy override (Pb) really changes the authorization
 * outcome on the live HTTP path, not just at resolver level: a panel that swaps in
 * a custom ChannelPolicy/MessagePolicy flips the decision against the default for
 * the SAME actor and route, while the default panel keeps the baseline behaviour
 * (parity). One fixture reuses parent:: to lock the extend-and-reuse contract.
 *
 * The custom panels carry no table prefix, so they resolve to the default chatom_*
 * schema RefreshDatabase already built; the model's persisted `panel` discriminator
 * selects the panel inside PanelPolicyResolver, and the matching ?panel= request
 * input keeps the controller's panel-aware lookups on the same schema.
 */
uses(RefreshDatabase::class);

// ---------------------------------------------------------------------------
// Actor wiring — a header-driven UserResolver bound via config
// ---------------------------------------------------------------------------

function overrideActor(string|int $id): Chatable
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

            return $id === null || $id === '' ? null : overrideActor($id);
        }

        public function resolveById(string|int $id): ?Chatable
        {
            return overrideActor($id);
        }
    };

    config()->set('chatom.user.resolver', $resolver::class);
    app()->instance($resolver::class, $resolver);
    config()->set('chatom.drivers.broadcast', 'null');
});

/**
 * The JSON request headers for acting as a given actor id.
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
 * Register a fresh PanelRegistry with the default panel plus the given custom
 * panel(s) as the container singleton every resolver reads from.
 */
function registerOverridePanels(Panel ...$panels): void
{
    $registry = new PanelRegistry;
    $registry->register((new DefaultChatPanel)->resolve());

    foreach ($panels as $panel) {
        $registry->register($panel);
    }

    app()->instance(PanelRegistry::class, $registry);
}

/**
 * A persisted channel on the given panel with the actor seated as a plain Member
 * (the default ChannelPolicy::view would PASS for them). The `panel` discriminator
 * is stamped so PanelPolicyResolver selects the matching panel.
 */
function channelOnPanelWithMember(string|int $actorId, string $panel): Channel
{
    $channel = Channel::query()->create([
        'type' => 'messaging',
        'name' => 'Room',
        'created_by' => 'c1acd519-2d4c-7b0f-b3fd-bf11e1a0542b',
        'panel' => $panel,
    ]);

    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'user_id' => $actorId,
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
 * decision to a 403.
 */
final readonly class AlwaysDenyChannelPolicy extends ChannelPolicy
{
    public function view(Chatable $actor, Channel $channel): bool
    {
        return false;
    }
}

/**
 * A channel policy that always ALLOWS view, flipping the default non-member-denied
 * decision to a 200.
 */
final readonly class AlwaysAllowChannelPolicy extends ChannelPolicy
{
    public function view(Chatable $actor, Channel $channel): bool
    {
        return true;
    }
}

/**
 * A message policy that reuses the default decision via parent:: and then ANDs an
 * extra (here always-false) guard — locking the extend-and-reuse contract while
 * flipping the rightful owner's edit to a 403.
 */
final readonly class TightenedMessagePolicy extends MessagePolicy
{
    public function update(Chatable $actor, Message $message): bool
    {
        return parent::update($actor, $message) && false;
    }
}

// ===========================================================================
// A. Channel-level flip — override DENIES where the default would allow
// ===========================================================================

it('403s a member viewing a channel on a panel whose ChannelPolicy denies view', function (): void {
    registerOverridePanels(
        (new Panel)->id('locked')->channelType('messaging')
            ->policies(['channel' => AlwaysDenyChannelPolicy::class]),
    );

    $channel = channelOnPanelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148', panel: 'locked');

    $this->getJson(
        overrideUrl('channels.show', ['channel' => $channel->getKey(), 'panel' => 'locked']),
        overrideHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertStatus(403);
});

it('lets the same member view an equivalent channel on the default panel (parity)', function (): void {
    // Same actor, same role, same type — but no override panel, so the default
    // ChannelPolicy passes the member: a clean 200 proving the flip is the override.
    registerOverridePanels(
        (new Panel)->id('locked')->channelType('messaging')
            ->policies(['channel' => AlwaysDenyChannelPolicy::class]),
    );

    $channel = channelOnPanelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148', panel: 'default');

    $this->getJson(
        overrideUrl('channels.show', ['channel' => $channel->getKey()]),
        overrideHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertOk()
        ->assertJsonPath('data.id', (string) $channel->getKey());
});

// ===========================================================================
// B. Channel-level flip — override ALLOWS where the default would deny
// ===========================================================================

it('lets a non-member view a channel on a panel whose ChannelPolicy allows view', function (): void {
    // The default ChannelPolicy denies a non-member (403); the override allows all,
    // so the very same request returns 200 — the opposite flip direction.
    registerOverridePanels(
        (new Panel)->id('open')->channelType('messaging')
            ->policies(['channel' => AlwaysAllowChannelPolicy::class]),
    );

    $channel = Channel::query()->create([
        'type' => 'messaging',
        'name' => 'Open',
        'created_by' => 'c1acd519-2d4c-7b0f-b3fd-bf11e1a0542b',
        'panel' => 'open',
    ]);

    $this->getJson(
        overrideUrl('channels.show', ['channel' => $channel->getKey(), 'panel' => 'open']),
        overrideHeaders('bed945e0-718a-8762-91b2-2dd13f70586a'),
    )->assertOk()
        ->assertJsonPath('data.id', (string) $channel->getKey());
});

it('403s the same non-member on an equivalent channel on the default panel (parity)', function (): void {
    registerOverridePanels(
        (new Panel)->id('open')->channelType('messaging')
            ->policies(['channel' => AlwaysAllowChannelPolicy::class]),
    );

    $channel = Channel::query()->create([
        'type' => 'messaging',
        'name' => 'Closed',
        'created_by' => 'c1acd519-2d4c-7b0f-b3fd-bf11e1a0542b',
        'panel' => 'default',
    ]);

    $this->getJson(
        overrideUrl('channels.show', ['channel' => $channel->getKey()]),
        overrideHeaders('bed945e0-718a-8762-91b2-2dd13f70586a'),
    )->assertStatus(403);
});

// ===========================================================================
// C. Message-level flip — custom MessagePolicy reuses parent:: and tightens
// ===========================================================================

it('403s the owner editing their message on a panel whose MessagePolicy tightens update', function (): void {
    registerOverridePanels(
        (new Panel)->id('strict')->channelType('messaging')
            ->policies(['message' => TightenedMessagePolicy::class]),
    );

    $channel = channelOnPanelWithMember('40e4f843-43db-52b4-6146-28f98abcc391', panel: 'strict');

    $message = Message::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_id' => '40e4f843-43db-52b4-6146-28f98abcc391',
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
        'body' => 'mine to edit',
        'panel' => 'strict',
    ]);

    $this->patchJson(
        overrideUrl('messages.update', ['message' => $message->getKey(), 'panel' => 'strict']),
        ['body' => 'edited', 'revision' => (int) $message->fresh()->revision],
        overrideHeaders('40e4f843-43db-52b4-6146-28f98abcc391'),
    )->assertStatus(403);

    // The body never changed: the override blocked the edit before it ran.
    expect($message->fresh()->body)->toBe('mine to edit');
});

it('lets the owner edit their message on the default panel (parity)', function (): void {
    // Same owner, same grant — but the default MessagePolicy::update (own + grant)
    // passes, so the parent:: branch the override reuses is itself proven to allow.
    registerOverridePanels(
        (new Panel)->id('strict')->channelType('messaging')
            ->policies(['message' => TightenedMessagePolicy::class]),
    );

    $channel = channelOnPanelWithMember('40e4f843-43db-52b4-6146-28f98abcc391', panel: 'default');

    $message = Message::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_id' => '40e4f843-43db-52b4-6146-28f98abcc391',
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
        'body' => 'mine to edit',
        'panel' => 'default',
    ]);

    $this->patchJson(
        overrideUrl('messages.update', ['message' => $message->getKey()]),
        ['body' => 'edited', 'revision' => (int) $message->fresh()->revision],
        overrideHeaders('40e4f843-43db-52b4-6146-28f98abcc391'),
    )->assertOk()
        ->assertJsonPath('data.body', 'edited');

    expect($message->fresh()->body)->toBe('edited');
});
