<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Notifications\Contracts\PushDriver;
use Chatom\Notifications\Data\PushNotificationData;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Chatom\Realtime\Contracts\ChannelNamer;
use Chatom\Realtime\Internal\DefaultChannelNamer;
use Chatom\Realtime\Internal\Services\TypingService;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\DriverTesting;
use Chatom\Testkit\Internal\Services\IsolatedSpaceDatabase;
use Chatom\Testkit\SchemaFixtures;
use Chatom\Tests\Fixtures\Spaces\Bound\AlphaAttachment;
use Chatom\Tests\Fixtures\Spaces\Bound\AlphaChannel;
use Chatom\Tests\Fixtures\Spaces\Bound\AlphaMember;
use Chatom\Tests\Fixtures\Spaces\Bound\AlphaMessage;
use Chatom\Tests\Fixtures\Spaces\Bound\BetaAttachment;
use Chatom\Tests\Fixtures\Spaces\Bound\BetaChannel;
use Chatom\Tests\Fixtures\Spaces\Bound\BetaMember;
use Chatom\Tests\Fixtures\Spaces\Bound\BetaMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

final readonly class TsciBotActor implements Actor
{
    public function __construct(private string $id) {}

    public function getChatomId(): string
    {
        return $this->id;
    }

    public function getChatomName(): string
    {
        return 'Helper';
    }

    public function getChatomAvatar(): ?string
    {
        return null;
    }
}

final readonly class TsciBotProvider implements ActorProvider
{
    public function type(): string
    {
        return 'bot';
    }

    public function kind(): ActorKind
    {
        return ActorKind::Agent;
    }

    public function recognizes(Actor $actor): bool
    {
        return $actor instanceof TsciBotActor;
    }

    public function resolveMany(array $ids): array
    {
        return array_combine($ids, array_map(static fn (string $id): Actor => new TsciBotActor($id), $ids));
    }

    public function fromRequest(Request $request): ?Actor
    {
        return null;
    }
}

/**
 * Realtime stays inside its space: two spaces hold a channel 1, and its broadcast and presence events
 * reach the driver with the space, so the namer gives them different channels. The default space keeps the frozen
 * names byte for byte, the PHP namer matches the vectors the JS client reads, and push keeps the actor type.
 */
uses(RefreshDatabase::class);

const TSCI_SENDER = 1;

// uuid7 spaces: the outbox writer always inserts a uuid id, so a bigint-keyed outbox rejects it (uuid spaces only for this test)
const TSCI_CHANNEL = '0199e7a2-6c1e-7b3a-9f4e-2d5c8a1b3e70';

beforeEach(function (): void {
    $this->bootedSpaces = app(SpaceRegistry::class);
});

afterEach(function (): void {
    app()->instance(SpaceRegistry::class, $this->bootedSpaces);
    IsolatedSpaceDatabase::tearDown();
});

/** @return array{alpha: Space, beta: Space} */
function tsciSpaces(): array
{
    IsolatedSpaceDatabase::register('tsci_alpha');
    IsolatedSpaceDatabase::register('tsci_beta');

    $alpha = (new Space)->id('alpha')->idStrategy('uuid7')->tablePrefix('alpha_chat')->connection('tsci_alpha')->channelType('messaging')
        ->models(['channel' => AlphaChannel::class, 'member' => AlphaMember::class, 'message' => AlphaMessage::class, 'attachment' => AlphaAttachment::class]);
    $beta = (new Space)->id('beta')->idStrategy('uuid7')->tablePrefix('beta_chat')->tables(['messages' => 'beta_posts'])->connection('tsci_beta')->channelType('messaging')
        ->models(['channel' => BetaChannel::class, 'member' => BetaMember::class, 'message' => BetaMessage::class, 'attachment' => BetaAttachment::class]);

    $registry = spaceRegistryFixture(app(SpaceRegistry::class), $alpha);
    $registry = spaceRegistryFixture($registry, $beta);
    (new SchemaFixtures)->migrate($registry->get('alpha'));
    (new SchemaFixtures)->migrate($registry->get('beta'));

    return ['alpha' => $registry->get('alpha'), 'beta' => $registry->get('beta')];
}

/** Channel 1 in both spaces with the sender seated, plus a notifiable member of another actor type in alpha. */
function tsciSeed(): void
{
    foreach ([[AlphaChannel::class, AlphaMember::class], [BetaChannel::class, BetaMember::class]] as [$channel, $member]) {
        $channel::query()->create(['id' => TSCI_CHANNEL, 'type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => (string) TSCI_SENDER]);
        $member::query()->create([
            'channel_id' => TSCI_CHANNEL, 'actor_type' => 'user', 'actor_id' => (string) TSCI_SENDER,
            'channel_role' => MemberRole::Owner, 'joined_at' => now(), 'notifications' => true,
        ]);
    }

    AlphaMember::query()->create([
        'channel_id' => TSCI_CHANNEL, 'actor_type' => 'bot', 'actor_id' => 'helper-7',
        'channel_role' => MemberRole::Member, 'joined_at' => now(), 'notifications' => true,
    ]);
}

function tsciSender(): Actor
{
    return new class implements Actor
    {
        public function getChatomId(): int
        {
            return TSCI_SENDER;
        }

        public function getChatomName(): string
        {
            return 'Sender';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

/** A broadcast spy that records each fan-out with the space and channel it was addressed to. */
function tsciBroadcastSpy(): stdClass
{
    $spy = new stdClass;
    $spy->calls = [];

    DriverTesting::register(app(), 'broadcast', 'tsci-spy', static fn (): BroadcastDriver => new class($spy) implements BroadcastDriver
    {
        public function __construct(private readonly stdClass $spy) {}

        public function toChannel(SpaceId $space, string $channelId, string $event, array $payload): void
        {
            $this->spy->calls[] = ['kind' => 'channel', 'space' => $space->value, 'channel' => $channelId, 'event' => $event, 'payload' => $payload];
        }

        public function toUser(ActorRef $actor, string $event, array $payload): void {}

        public function toPresence(SpaceId $space, string $channelId, string $event, array $payload): void
        {
            $this->spy->calls[] = ['kind' => 'presence', 'space' => $space->value, 'channel' => $channelId, 'event' => $event, 'payload' => $payload];
        }
    });
    ChatomConfig::set('chatom.drivers.broadcast', 'tsci-spy');

    return $spy;
}

/** @return list<array{kind: string, space: string, channel: string, event: string, payload: array<string, mixed>}> */
function tsciCalls(stdClass $spy, string $kind, string $event): array
{
    return array_values(array_filter($spy->calls, static fn (array $call): bool => $call['kind'] === $kind && $call['event'] === $event));
}

it('names the frozen default-space channels byte for byte', function (): void {
    $names = app(ChannelNamer::class);
    $default = SpaceId::from('default');

    expect($names)->toBeInstanceOf(DefaultChannelNamer::class)
        ->and($names->channel($default, '0199e7a2-6c1e-7b3a-9f4e-2d5c8a1b3e70'))->toBe('chatom.channel.0199e7a2-6c1e-7b3a-9f4e-2d5c8a1b3e70')
        ->and($names->presence($default, '42'))->toBe('chatom.channel.42')
        ->and($names->user(ActorRef::of('user', '0199e7a2-6c1e-7b3a-9f4e-2d5c8a1b3e70')))->toBe('chatom.user.user:0199e7a2-6c1e-7b3a-9f4e-2d5c8a1b3e70');
});

it('matches the channel-name vectors the JS client reads', function (): void {
    /** @var array{segments: list<array{value: string, segment: string}>, channels: list<array{space: string, channel: string, name: string}>, users: list<array{type: string, id: string, name: string}>} $vectors */
    $vectors = json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/Realtime/channel-names.json'), true, flags: JSON_THROW_ON_ERROR);
    $names = new DefaultChannelNamer;

    foreach ($vectors['segments'] as $vector) {
        expect(DefaultChannelNamer::segment($vector['value']))->toBe($vector['segment']);
    }

    foreach ($vectors['channels'] as $vector) {
        expect($names->channel(SpaceId::from($vector['space']), $vector['channel']))->toBe($vector['name'])
            ->and($names->presence(SpaceId::from($vector['space']), $vector['channel']))->toBe($vector['name']);
    }

    foreach ($vectors['users'] as $vector) {
        expect($names->user(ActorRef::of($vector['type'], $vector['id'])))->toBe($vector['name']);
    }
});

it('keeps an encoded segment free of the dot Laravel splits channel parameters on', function (): void {
    foreach (['a.b', 'ü', '~x', 'a b', str_repeat('.', 64)] as $value) {
        $segment = DefaultChannelNamer::segment($value);

        expect($segment)->toStartWith('~')->and($segment)->toMatch('/^~[A-Za-z0-9_-]*$/');
    }
});

it('publishes message.created of channel 1 of two spaces on two different channels', function (): void {
    $spy = tsciBroadcastSpy();
    tsciSpaces();
    tsciSeed();

    foreach (['alpha', 'beta'] as $space) {
        app(MessageService::class)->send(new SendMessageInput(channelId: TSCI_CHANNEL, sender: tsciSender(), body: 'hello '.$space, space: $space));
    }

    $calls = tsciCalls($spy, 'channel', 'chatom.message.created');
    $names = app(ChannelNamer::class);
    $published = array_map(static fn (array $call): string => $names->channel(SpaceId::from($call['space']), $call['channel']), $calls);

    expect(array_column($calls, 'space'))->toBe(['alpha', 'beta'])
        ->and(array_column($calls, 'channel'))->toBe([TSCI_CHANNEL, TSCI_CHANNEL])
        ->and($published)->toBe(['chatom.space.alpha.channel.'.TSCI_CHANNEL, 'chatom.space.beta.channel.'.TSCI_CHANNEL])
        ->and(array_map(static fn (array $call): mixed => $call['payload']['chatomspace'] ?? null, $calls))->toBe(['alpha', 'beta']);
});

it('publishes typing of channel 1 of two spaces on two different presence channels', function (): void {
    $spy = tsciBroadcastSpy();
    tsciSpaces();
    tsciSeed();

    app(TypingService::class)->start(AlphaChannel::query()->findOrFail(TSCI_CHANNEL), tsciSender());
    app(TypingService::class)->start(BetaChannel::query()->findOrFail(TSCI_CHANNEL), tsciSender());

    $calls = tsciCalls($spy, 'presence', 'chatom.typing.started');
    $names = app(ChannelNamer::class);

    expect(array_map(static fn (array $call): string => $names->presence(SpaceId::from($call['space']), $call['channel']), $calls))
        ->toBe(['chatom.space.alpha.channel.'.TSCI_CHANNEL, 'chatom.space.beta.channel.'.TSCI_CHANNEL]);
});

it('hands push the offline members as actor refs that keep their type', function (): void {
    $spy = new stdClass;
    $spy->sent = [];
    DriverTesting::register(app(), 'push', 'tsci-push', static fn (): PushDriver => new class($spy) implements PushDriver
    {
        public function __construct(private readonly stdClass $spy) {}

        public function send(ActorRef $recipient, PushNotificationData $notification): void
        {
            $this->spy->sent[] = $recipient;
        }

        public function sendBulk(array $recipients, PushNotificationData $notification): void {}
    });
    ChatomConfig::override([
        'chatom.drivers.push' => 'tsci-push',
        'chatom.actors.providers' => [TsciBotProvider::class, ...ChatomConfig::actorProviders()],
    ]);
    tsciSpaces();
    tsciSeed();

    app(MessageService::class)->send(new SendMessageInput(channelId: TSCI_CHANNEL, sender: tsciSender(), body: 'ping', space: 'alpha'));
    app(DeliveryRelay::class)->processSpace(SpaceId::from('alpha'), 20);
    app(DeliveryRelay::class)->processSpace(SpaceId::from('alpha'), 20);

    expect($spy->sent)->toHaveCount(1)
        ->and($spy->sent[0])->toBeInstanceOf(ActorRef::class)
        ->and($spy->sent[0]->equals(ActorRef::of('bot', 'helper-7')))->toBeTrue();
});
