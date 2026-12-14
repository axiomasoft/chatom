<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Models\Channel;
use Chatom\ChatManager;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Notifications\Contracts\PushDriver;
use Chatom\Notifications\Data\PushNotificationData;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\DefaultSpaceProvider;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\DriverTesting;
use Illuminate\Foundation\Testing\DatabaseMigrations;

/**
 * Proves the per-space driver override (Pc) is really consumed by the send
 * pipeline, not just stored on the VO: a space that declares driver('broadcast',
 * 'spy') / driver('push', 'spy') routes the after-commit fan-out into the spy,
 * while a send on the default space (no override) leaves the spy untouched and
 * keeps using the configured default (parity).
 *
 * The override space carries no table prefix / model map, so it resolves to the
 * default chatom_* schema RefreshDatabase already built; the SendMessageInput space
 * field selects the space inside BroadcastMessage / NotifyOfflineMembers. The
 * fan-out is deferred via DB::afterCommit, but MessageService::send runs its own
 * transaction, so afterCommit flushes synchronously here (the spy fires before
 * send() returns) — exactly as the existing broadcast-pipe atomicity tests rely on.
 */
uses(DatabaseMigrations::class);

beforeEach(function (): void {
    // The configured default broadcast driver is the shipped Null driver, so a
    // default-space send stays silent and the parity assertion is unambiguous.
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

// ---------------------------------------------------------------------------
// Fixtures — Actor stub, channel+member helpers, space registration
// ---------------------------------------------------------------------------

function driverSender(string|int $id = '136304e6-b54e-b7f0-ba31-897fcb5d783a', string $name = 'Alice'): Actor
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

/**
 * A persisted channel on the given space with the sender seated as a Member so
 * AuthorizeSender passes. The `space` discriminator is stamped so the side-effect
 * pipes resolve the matching space from $data->space.
 */
function driverChannelWithMember(Actor $sender, string $space = 'default'): Channel
{
    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => (string) $sender->getChatomId(),
    ]);

    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => $sender->getChatomId(),
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    return $channel;
}

/**
 * Seat a second, notifiable member (not the sender) with no presence heartbeat,
 * so NotifyOfflineMembers treats them as an offline recipient and fans the push
 * out. Mirrors the existing NotifyOfflineMembers fixtures.
 */
function seatOfflineRecipient(Channel $channel, string $userId = '7578fb50-0843-9df3-3709-ddc32d449b49'): void
{
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => $userId,
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);
}

/**
 * Register a fresh SpaceRegistry singleton with the built-in default space plus
 * the given custom space(s), exactly as the other space-override feature tests do.
 */
function registerDriverSpaces(Space ...$spaces): void
{
    $registry = new SpaceRegistry;
    $registry = spaceRegistryFixture($registry, (new DefaultSpaceProvider)->space(new Space));

    foreach ($spaces as $space) {
        $registry = spaceRegistryFixture($registry, $space);
    }

    app()->instance(SpaceRegistry::class, $registry);
}

function driverMessageService(): MessageService
{
    return app(MessageService::class);
}

/**
 * A spy BroadcastDriver registered as 'spy' on the singleton ChatManager. The
 * holder records every toChannel() call and its arguments, so the test can assert
 * the override actually routed the fan-out here (and with the right payload).
 */
function registerBroadcastSpyDriver(): stdClass
{
    $spy = new stdClass;
    $spy->channelCalls = [];

    /** @var ChatManager $manager */
    $manager = app(ChatManager::class);

    DriverTesting::register(app(), 'broadcast', 'spy', static function () use ($spy): BroadcastDriver {
        return new class($spy) implements BroadcastDriver
        {
            public function __construct(private readonly stdClass $spy) {}

            public function toChannel(SpaceId $space, string $channelId, string $event, array $payload): void
            {
                $this->spy->channelCalls[] = [
                    'channelId' => $channelId,
                    'event' => $event,
                    'payload' => $payload,
                ];
            }

            public function toUser(ActorRef $actor, string $event, array $payload): void {}

            public function toPresence(SpaceId $space, string $channelId, string $event, array $payload): void {}
        };
    });

    return $spy;
}

/**
 * A spy PushDriver registered as 'spy' on the singleton ChatManager. The holder
 * records every send() call so the test can assert the push override routed
 * the offline fan-out here.
 */
function registerPushSpyDriver(): stdClass
{
    $spy = new stdClass;
    $spy->calls = [];

    /** @var ChatManager $manager */
    $manager = app(ChatManager::class);

    DriverTesting::register(app(), 'push', 'spy', static function () use ($spy): PushDriver {
        return new class($spy) implements PushDriver
        {
            public function __construct(private readonly stdClass $spy) {}

            public function send(ActorRef $recipient, PushNotificationData $notification): void
            {
                $this->spy->calls[] = $recipient;
            }

            public function sendBulk(array $recipients, PushNotificationData $notification): void {}
        };
    });

    return $spy;
}

// ===========================================================================
// B. broadcast override — the spy receives toChannel only on the spy space
// ===========================================================================

it('routes the broadcast into the spy on the override space', function (): void {
    $spy = registerBroadcastSpyDriver();

    registerDriverSpaces(
        (new Space)->id('realtime')->tablePrefix('chatom')->channelType('messaging')
            ->driver('broadcast', 'spy'),
    );

    $sender = driverSender();
    $channel = driverChannelWithMember($sender, space: 'realtime');

    driverMessageService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'broadcast me',
        space: 'realtime',
    ));
    app(DeliveryRelay::class)->processSpace(SpaceId::from('realtime'), 100);

    expect(array_column($spy->channelCalls, 'event'))->toBe(['chatom.message.created']);
});

it('does NOT route the broadcast into the spy on the default space (parity)', function (): void {
    // Same spy registered, same send — but no override space, so the default space
    // keeps the configured Null driver and the spy stays untouched.
    $spy = registerBroadcastSpyDriver();

    registerDriverSpaces(
        (new Space)->id('realtime')->tablePrefix('chatom')->channelType('messaging')
            ->driver('broadcast', 'spy'),
    );

    $sender = driverSender();
    $channel = driverChannelWithMember($sender, space: 'default');

    driverMessageService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'default broadcast',
        space: 'default',
    ));

    expect($spy->channelCalls)->toBe([]);
});

it('falls back to the configured default broadcast driver when the space sets no override', function (): void {
    // A space that exists but declares no broadcast override behaves identically to
    // the default space: the configured Null driver, spy untouched.
    $spy = registerBroadcastSpyDriver();

    registerDriverSpaces(
        (new Space)->id('plain')->tablePrefix('chatom')->channelType('messaging'),
    );

    $sender = driverSender();
    $channel = driverChannelWithMember($sender, space: 'plain');

    driverMessageService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'no override',
        space: 'plain',
    ));

    expect($spy->channelCalls)->toBe([]);
});

// ===========================================================================
// B. push override — the spy receives sendBulk only on the spy space
// ===========================================================================

it('routes the offline push fan-out into the spy driver named by the space override', function (): void {
    $spy = registerPushSpyDriver();

    registerDriverSpaces(
        (new Space)->id('mobile')->tablePrefix('chatom')->channelType('messaging')
            ->driver('push', 'spy'),
    );

    $sender = driverSender();
    $channel = driverChannelWithMember($sender, space: 'mobile');
    seatOfflineRecipient($channel);

    driverMessageService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'ping the offline member',
        space: 'mobile',
    ));
    $relay = app(DeliveryRelay::class);
    $relay->processSpace(SpaceId::from('mobile'), 100);
    $relay->processSpace(SpaceId::from('mobile'), 100);

    expect($spy->calls)->toHaveCount(1)
        // The offline recipient (not the sender) is the only push target.
        ->and(array_map('strval', $spy->calls))->toBe(['user:7578fb50-0843-9df3-3709-ddc32d449b49']);
});

it('does NOT route the push into the spy on the default space (parity)', function (): void {
    $spy = registerPushSpyDriver();

    registerDriverSpaces(
        (new Space)->id('mobile')->tablePrefix('chatom')->channelType('messaging')
            ->driver('push', 'spy'),
    );

    $sender = driverSender();
    $channel = driverChannelWithMember($sender, space: 'default');
    seatOfflineRecipient($channel);

    driverMessageService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'default push',
        space: 'default',
    ));
    $relay = app(DeliveryRelay::class);
    $relay->processSpace(SpaceId::from('default'), 100);
    $relay->processSpace(SpaceId::from('default'), 100);

    // The default space keeps the configured Null push driver: spy never called.
    expect($spy->calls)->toBe([]);
});

it('falls back to the configured default push driver when the space sets no override', function (): void {
    $spy = registerPushSpyDriver();

    registerDriverSpaces(
        (new Space)->id('plain')->tablePrefix('chatom')->channelType('messaging'),
    );

    $sender = driverSender();
    $channel = driverChannelWithMember($sender, space: 'plain');
    seatOfflineRecipient($channel);

    driverMessageService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'no push override',
        space: 'plain',
    ));
    $relay = app(DeliveryRelay::class);
    $relay->processSpace(SpaceId::from('plain'), 100);
    $relay->processSpace(SpaceId::from('plain'), 100);

    expect($spy->calls)->toBe([]);
});
