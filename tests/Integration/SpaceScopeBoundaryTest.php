<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Attachments\Models\Attachment;
use Chatom\Broadcasting\Internal\Services\RealtimePublisher;
use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\Channels\Models\Channel;
use Chatom\Chatom;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Exceptions\RateLimitExceededException;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Internal\Views\MessageViewMapper;
use Chatom\Messages\Models\Message;
use Chatom\Messages\Pipeline\MessageMutation;
use Chatom\Operations\Internal\Pipeline\OperationStart;
use Chatom\Operations\Internal\Pipeline\RunningOperation;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Chatom\Realtime\Internal\Services\TypingService;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Exceptions\UnknownSpaceException;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;
use Chatom\Spaces\Space;
use Chatom\Testkit\DriverTesting;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Chatom\Testkit\Internal\Services\IsolatedSpaceDatabase;
use Chatom\Testkit\SchemaFixtures;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;

uses(DatabaseMigrations::class);

afterEach(function (): void {
    IsolatedSpaceDatabase::tearDown();
});

function scopeBoundActor(string|int $id): Actor
{
    return new class($id) implements Actor
    {
        public function __construct(private readonly string|int $id) {}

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

            return $id === null || $id === '' ? null : scopeBoundActor($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return scopeBoundActor($id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

/**
 * @return array<string, string>
 */
function scopeBoundHeaders(string|int $actorId): array
{
    return ['X-Chatom-Actor' => (string) $actorId];
}

function scopeBoundUrl(string $name, array $parameters = []): string
{
    return route('chatom.'.$name, $parameters);
}

function scopeBoundBindSpaces(Space $alpha, Space $beta): void
{
    $registry = new SpaceRegistry;
    $registry = spaceRegistryFixture($registry, (new Space)->id('default')->channelType('messaging'));
    $registry = spaceRegistryFixture($registry, $alpha);
    $registry = spaceRegistryFixture($registry, $beta);
    app()->instance(SpaceRegistry::class, $registry);
    app()->forgetInstance(Chatom::class);
}

function scopeBoundIsolatedPair(): array
{
    IsolatedSpaceDatabase::register('scope_alpha');
    IsolatedSpaceDatabase::register('scope_beta');

    $alpha = (new Space)
        ->id('alpha')->tablePrefix('chatom')
        ->connection('scope_alpha')
        ->channelType('messaging')
        ->setting('slow_mode', 60)
        ->models([
            'channel' => ScopeBoundAlphaChannel::class,
            'member' => ScopeBoundAlphaMember::class,
            'message' => ScopeBoundAlphaMessage::class,
            'attachment' => ScopeBoundAlphaAttachment::class,
        ]);
    $beta = (new Space)
        ->id('beta')->tablePrefix('chatom')
        ->connection('scope_beta')
        ->channelType('messaging')
        ->setting('slow_mode', 60)
        ->models([
            'channel' => ScopeBoundBetaChannel::class,
            'member' => ScopeBoundBetaMember::class,
            'message' => ScopeBoundBetaMessage::class,
            'attachment' => ScopeBoundBetaAttachment::class,
        ]);

    scopeBoundBindSpaces($alpha, $beta);
    $alpha = app(SpaceRegistry::class)->get('alpha');
    $beta = app(SpaceRegistry::class)->get('beta');
    (new SchemaFixtures)->migrate($alpha);
    (new SchemaFixtures)->migrate($beta);

    return [$alpha, $beta];
}

function scopeBoundSeat(string $space, Actor $sender, string $channelId = 'bbbbbbbb-bbbb-7bbb-bbbb-bbbbbbbbbbbb'): Channel
{
    $channelClass = $space === 'alpha' ? ScopeBoundAlphaChannel::class : ScopeBoundBetaChannel::class;
    $memberClass = $space === 'alpha' ? ScopeBoundAlphaMember::class : ScopeBoundBetaMember::class;

    $channel = $channelClass::query()->create([
        'id' => $channelId,
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => (string) $sender->getChatomId(),
    ]);

    $memberClass::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => $sender->getChatomId(),
        'channel_role' => MemberRole::Owner,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    return $channel;
}

function scopeBoundDefaultChannel(string|int $actorId): Channel
{
    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => (string) $actorId,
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

it('404s unknown_space for an unknown HTTP selector before lookup', function (): void {
    $actorId = 'aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa';
    $channel = scopeBoundDefaultChannel($actorId);

    $response = $this->getJson(
        scopeBoundUrl('channels.show', ['channel' => $channel->getKey(), 'space' => 'ghost']),
        scopeBoundHeaders($actorId),
    );

    $response->assertNotFound()
        ->assertJson(['code' => 'unknown_space']);

    expect($response->json('detail'))->not->toContain((string) $channel->getKey())
        ->and($response->json())->not->toHaveKey('data');
});

it('404s unknown_space for a non-string HTTP selector', function (): void {
    $actorId = 'aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa';
    $channel = scopeBoundDefaultChannel($actorId);

    $this->getJson(
        scopeBoundUrl('channels.show', ['channel' => $channel->getKey()]).'?space[]=x',
        scopeBoundHeaders($actorId),
    )->assertNotFound()
        ->assertJson(['code' => 'unknown_space']);
});

it('lets HTTP and PHP agree on an omitted selector as the default space', function (): void {
    $actorId = 'aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa';
    $channel = scopeBoundDefaultChannel($actorId);

    $this->getJson(
        scopeBoundUrl('channels.show', ['channel' => $channel->getKey()]),
        scopeBoundHeaders($actorId),
    )->assertOk()
        ->assertJsonPath('data.id', (string) $channel->getKey());

    $found = app(ChannelService::class)->find(id: (string) $channel->getKey(), space: null);

    expect($found)->not->toBeNull()
        ->and((string) $found->getKey())->toBe((string) $channel->getKey());
});

it('throws UnknownSpaceException for an unknown PHP space selector', function (): void {
    expect(fn () => app(ChannelService::class)->find(id: 'bbbbbbbb-bbbb-7bbb-bbbb-bbbbbbbbbbbb', space: 'ghost'))
        ->toThrow(UnknownSpaceException::class, 'Unknown chatom space [ghost].');

    expect(fn () => app(MessageService::class)->send(new SendMessageInput(
        channelId: 'bbbbbbbb-bbbb-7bbb-bbbb-bbbbbbbbbbbb',
        sender: scopeBoundActor('aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa'),
        body: 'nope',
        space: 'ghost',
    )))->toThrow(UnknownSpaceException::class);
});

it('does not disclose a foreign overlapping channel id on the wrong space', function (): void {
    scopeBoundIsolatedPair();
    $sender = scopeBoundActor('aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa');
    $channelId = 'bbbbbbbb-bbbb-7bbb-bbbb-bbbbbbbbbbbb';
    scopeBoundSeat('alpha', $sender, $channelId);

    expect(app(ChannelService::class)->find(id: $channelId, space: 'beta'))->toBeNull();

    $response = $this->getJson(
        scopeBoundUrl('channels.show', ['channel' => $channelId, 'space' => 'beta']),
        scopeBoundHeaders($sender->getChatomId()),
    );

    $response->assertNotFound()
        ->assertJson(['code' => 'channel_not_found']);

    expect($response->json('detail'))->toBe("Unknown chatom channel [{$channelId}].")
        ->and($response->json('detail'))->not->toContain('alpha');
});

it('lets the owner read the overlapping id on its own space', function (): void {
    scopeBoundIsolatedPair();
    $sender = scopeBoundActor('aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa');
    $channelId = 'bbbbbbbb-bbbb-7bbb-bbbb-bbbbbbbbbbbb';
    scopeBoundSeat('alpha', $sender, $channelId);

    $this->getJson(
        scopeBoundUrl('channels.show', ['channel' => $channelId, 'space' => 'alpha']),
        scopeBoundHeaders($sender->getChatomId()),
    )->assertOk()
        ->assertJsonPath('data.id', $channelId);
});

it('keeps slow-mode cache claims from crossing overlapping channel ids', function (): void {
    scopeBoundIsolatedPair();
    $sender = scopeBoundActor('aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa');
    $channelId = 'bbbbbbbb-bbbb-7bbb-bbbb-bbbbbbbbbbbb';
    scopeBoundSeat('alpha', $sender, $channelId);
    scopeBoundSeat('beta', $sender, $channelId);

    app(MessageService::class)->send(new SendMessageInput(
        channelId: $channelId,
        sender: $sender,
        body: 'alpha first',
        space: 'alpha',
    ));

    expect(fn () => app(MessageService::class)->send(new SendMessageInput(
        channelId: $channelId,
        sender: $sender,
        body: 'alpha too soon',
        space: 'alpha',
    )))->toThrow(RateLimitExceededException::class);

    $beta = app(MessageService::class)->send(new SendMessageInput(
        channelId: $channelId,
        sender: $sender,
        body: 'beta still allowed',
        space: 'beta',
    ));

    expect($beta->body)->toBe('beta still allowed');
});

it('keeps typing keys from crossing overlapping channel ids', function (): void {
    scopeBoundIsolatedPair();
    $sender = scopeBoundActor('aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa');
    $channelId = 'bbbbbbbb-bbbb-7bbb-bbbb-bbbbbbbbbbbb';
    $alpha = scopeBoundSeat('alpha', $sender, $channelId);
    $beta = scopeBoundSeat('beta', $sender, $channelId);

    app(TypingService::class)->start($alpha, $sender);

    expect(app(TypingService::class)->typingIn($alpha)->all())->toBe(['user:'.(string) $sender->getChatomId()])
        ->and(app(TypingService::class)->typingIn($beta)->all())->toBe([]);
});

it('stamps space on broadcast payloads and never defaults an unknown discriminator', function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'scope-spy');

    $spy = new stdClass;
    $spy->channelCalls = [];

    DriverTesting::register(app(), 'broadcast', 'scope-spy', static function () use ($spy): BroadcastDriver {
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

    $actorId = 'aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa';
    $channel = scopeBoundDefaultChannel($actorId);
    $message = Message::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_type' => 'user', 'sender_id' => $actorId,
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
        'body' => 'edited',
    ]);

    $operation = static function (string $spaceId) use ($actorId, $channel, $message): RunningOperation {
        $context = new RunningOperation(new OperationStart(
            operation: 'message.edit',
            operationId: 'scope-boundary',
            space: SpaceId::from($spaceId),
            connection: 'sqlite',
            actor: ActorRef::of('user', $actorId),
            origin: ActorKind::Human,
            command: new SendMessageInput(channelId: (string) $channel->getKey(), sender: scopeBoundActor($actorId), body: 'edited'),
        ));
        $context->put(new MessageMutation(app(MessageViewMapper::class)->map($message, app(SpaceRegistry::class)->get('default'))));

        return $context;
    };

    $intent = ['event' => OutboxEvent::MessageUpdated, 'eventId' => 'message.updated:scope-boundary',
        'payload' => ['id' => (string) $message->getKey(), 'channel_id' => (string) $channel->getKey(), 'body' => 'edited'],
        'topic' => (string) $channel->getKey(), 'resourceRevision' => 1, 'channelPosition' => 1];
    $snapshots = app(RealtimePublisher::class)->capture($operation('default'), $intent);

    expect($snapshots)->toHaveCount(1)->and($snapshots[0]['envelope']['chatomspace'])->toBe('default')
        ->and($spy->channelCalls)->toBe([]);

    expect(fn () => app(RealtimePublisher::class)->capture($operation('ghost'), $intent))
        ->toThrow(UnknownSpaceException::class);
});

class ScopeBoundAlphaChannel extends Channel
{
    use HasChatomSpace;

    protected string $chatomSpace = 'alpha';

    protected string $chatomEntity = 'channels';
}

class ScopeBoundAlphaMember extends ChannelMember
{
    use HasChatomSpace;

    protected string $chatomSpace = 'alpha';

    protected string $chatomEntity = 'members';
}

class ScopeBoundAlphaMessage extends Message
{
    use HasChatomSpace;

    protected string $chatomSpace = 'alpha';

    protected string $chatomEntity = 'messages';
}

class ScopeBoundAlphaAttachment extends Attachment
{
    use HasChatomSpace;

    protected string $chatomSpace = 'alpha';

    protected string $chatomEntity = 'attachments';
}

class ScopeBoundBetaChannel extends Channel
{
    use HasChatomSpace;

    protected string $chatomSpace = 'beta';

    protected string $chatomEntity = 'channels';
}

class ScopeBoundBetaMember extends ChannelMember
{
    use HasChatomSpace;

    protected string $chatomSpace = 'beta';

    protected string $chatomEntity = 'members';
}

class ScopeBoundBetaMessage extends Message
{
    use HasChatomSpace;

    protected string $chatomSpace = 'beta';

    protected string $chatomEntity = 'messages';
}

class ScopeBoundBetaAttachment extends Attachment
{
    use HasChatomSpace;

    protected string $chatomSpace = 'beta';

    protected string $chatomEntity = 'attachments';
}
