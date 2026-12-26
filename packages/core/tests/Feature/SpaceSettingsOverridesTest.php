<?php

declare(strict_types=1);

use Carbon\CarbonInterface;
use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Internal\Services\DefinitionsLoader;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Core\Tests\Support\TestActor;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Http\Internal\Contract\PaginationQuery;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Enums\RejectionCode;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Data\EditMessageInput;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Realtime\Contracts\PresenceStore;
use Chatom\Realtime\Internal\Services\TypingService;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;
use Chatom\Spaces\Space;
use Chatom\Testkit\SchemaFixtures;
use Illuminate\Http\Request;

final class LongformSpaceChannel extends Channel
{
    use HasChatomSpace;

    protected string $chatomSpace = 'longform';

    #[Override]
    protected string $chatomEntity = 'channels';
}

final class LongformSpaceMember extends ChannelMember
{
    use HasChatomSpace;

    protected string $chatomSpace = 'longform';

    #[Override]
    protected string $chatomEntity = 'members';
}

final class LongformSpaceMessage extends Message
{
    use HasChatomSpace;

    protected string $chatomSpace = 'longform';

    #[Override]
    protected string $chatomEntity = 'messages';
}

final class LongformSpaceProvider extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space
            ->id('longform')
            ->tablePrefix('longform_chat')
            ->channelType('messaging')
            ->models([
                'channel' => LongformSpaceChannel::class,
                'member' => LongformSpaceMember::class,
                'message' => LongformSpaceMessage::class,
            ])
            ->settings([
                'messages.max_length' => 80_000,
                'messages.max_content_bytes' => 262_144,
                'messages.max_nodes' => 10_000,
                'messages.max_depth' => 16,
                'content_filters.blocklist' => ['space_forbidden'],
                'pagination.default_limit' => 2,
                'pagination.max_limit' => 150,
                'presence.typing_ttl' => 45,
            ]);
    }
}

final readonly class SpaceOverrideHeaderActorProvider implements ActorProvider
{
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
        foreach ($ids as $id) {
            $resolved[$id] = new TestActor($id);
        }

        return $resolved;
    }

    public function recognizes(Actor $actor): bool
    {
        return $actor instanceof TestActor;
    }

    public function fromRequest(Request $request): ?Actor
    {
        $header = $request->header('X-Test-Actor');

        return is_string($header) && $header !== '' ? new TestActor($header) : null;
    }
}

beforeEach(function (): void {
    ChatomConfig::override([
        'chatom.drivers.broadcast' => 'null',
        'chatom.actors.providers' => [SpaceOverrideHeaderActorProvider::class],
        'chatom.spaces' => [LongformSpaceProvider::class],
        'chatom.content_filters.blocklist' => ['global_banned'],
        'chatom.pagination.default_limit' => 50,
        'chatom.pagination.max_limit' => 100,
        'chatom.presence.typing_ttl' => 5,
    ]);

    $registry = app(SpaceRegistry::class);
    (new SchemaFixtures)->migrate($registry->get('default'));
    (new SchemaFixtures)->migrate($registry->get('longform'));
});

afterEach(function (): void {
    $registry = app(SpaceRegistry::class);
    (new SchemaFixtures)->rollback($registry->get('longform'));
    (new SchemaFixtures)->rollback($registry->get('default'));
});

function seedSpaceChannel(string $space, TestActor $actor): Channel
{
    $channelClass = $space === 'longform' ? LongformSpaceChannel::class : Channel::class;
    $memberClass = $space === 'longform' ? LongformSpaceMember::class : ChannelMember::class;

    /** @var Channel $channel */
    $channel = $channelClass::query()->create([
        'type' => 'messaging',
        'created_by_type' => 'user',
        'created_by_id' => $actor->getChatomId(),
    ]);

    $memberClass::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user',
        'actor_id' => $actor->getChatomId(),
        'channel_role' => MemberRole::Owner,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    return $channel;
}

it('accepts an 80KB send and edit via PHP API and HTTP in a space with raised limits while default rejects it', function (): void {
    $actor = new TestActor('actor-1');
    $defaultChannel = seedSpaceChannel('default', $actor);
    $longformChannel = seedSpaceChannel('longform', $actor);

    $body80k = str_repeat('a', 80_000);
    $edited80k = str_repeat('b', 80_000);

    // PHP API: longform accepts 80KB send & edit
    $service = app(MessageService::class);
    $sent = $service->send(new SendMessageInput(
        channelId: (string) $longformChannel->getKey(),
        sender: $actor,
        body: $body80k,
        space: 'longform',
    ));
    expect(strlen($sent->body))->toBe(80_000);

    $edited = $service->edit(
        message: $sent,
        data: new EditMessageInput(
            body: $edited80k,
            content: MessageDocument::fromPlainText($edited80k),
            expectedRevision: (int) $sent->revision,
            space: 'longform',
        ),
        actor: $actor,
    );
    expect(strlen($edited->body))->toBe(80_000);

    // PHP API: default rejects 80KB send (content_too_large before length check)
    expect(fn () => $service->send(new SendMessageInput(
        channelId: (string) $defaultChannel->getKey(),
        sender: $actor,
        body: $body80k,
        space: 'default',
    )))->toThrow(MessageRejectedException::class);

    // HTTP API: longform accepts 80KB send & edit
    $headers = ['X-Test-Actor' => 'actor-1'];
    $sendResponse = $this->withHeaders($headers)->postJson(
        "/api/v1/chatom/channels/{$longformChannel->getKey()}/messages?space=longform",
        ['body' => $body80k],
    );
    $sendResponse->assertStatus(201);
    $messageId = (string) $sendResponse->json('data.id');
    $revision = (int) $sendResponse->json('data.revision');

    $editResponse = $this->withHeaders($headers)->patchJson(
        "/api/v1/chatom/messages/{$messageId}?space=longform",
        ['body' => $edited80k, 'revision' => $revision],
    );
    $editResponse->assertStatus(200);
    expect(strlen((string) $editResponse->json('data.body')))->toBe(80_000);

    // HTTP API: default rejects 80KB send and edit at validation edge
    $this->withHeaders($headers)->postJson(
        "/api/v1/chatom/channels/{$defaultChannel->getKey()}/messages",
        ['body' => $body80k],
    )->assertStatus(422);

    $smallDefault = $service->send(new SendMessageInput(
        channelId: (string) $defaultChannel->getKey(),
        sender: $actor,
        body: 'short',
        space: 'default',
    ));

    $this->withHeaders($headers)->patchJson(
        "/api/v1/chatom/messages/{$smallDefault->getKey()}",
        ['body' => $edited80k, 'revision' => (int) $smallDefault->revision],
    )->assertStatus(422);
});

it('isolates per-space content_filters.blocklist across send and edit', function (): void {
    $actor = new TestActor('actor-2');
    $defaultChannel = seedSpaceChannel('default', $actor);
    $longformChannel = seedSpaceChannel('longform', $actor);
    $service = app(MessageService::class);

    // Longform overrides blocklist to ['space_forbidden'], so 'global_banned' is allowed there
    $longformMsg = $service->send(new SendMessageInput(
        channelId: (string) $longformChannel->getKey(),
        sender: $actor,
        body: 'contains global_banned term',
        space: 'longform',
    ));
    expect($longformMsg->body)->toBe('contains global_banned term');

    // Longform rejects 'space_forbidden' on send
    try {
        $service->send(new SendMessageInput(
            channelId: (string) $longformChannel->getKey(),
            sender: $actor,
            body: 'contains SPACE_FORBIDDEN term',
            space: 'longform',
        ));
        test()->fail('Expected longform send to reject space_forbidden.');
    } catch (MessageRejectedException $e) {
        expect($e->reason()->code())->toBe(RejectionCode::BlockedContent->value);
    }

    // Longform rejects 'space_forbidden' on edit
    try {
        $service->edit(
            message: $longformMsg,
            data: new EditMessageInput(
                body: 'now space_forbidden',
                content: MessageDocument::fromPlainText('now space_forbidden'),
                expectedRevision: (int) $longformMsg->revision,
                space: 'longform',
            ),
            actor: $actor,
        );
        test()->fail('Expected longform edit to reject space_forbidden.');
    } catch (MessageRejectedException $e) {
        expect($e->reason()->code())->toBe(RejectionCode::BlockedContent->value);
    }

    // Default rejects 'global_banned' on send and edit, while allowing 'space_forbidden'
    $defaultMsg = $service->send(new SendMessageInput(
        channelId: (string) $defaultChannel->getKey(),
        sender: $actor,
        body: 'space_forbidden is fine here',
        space: 'default',
    ));
    expect($defaultMsg->body)->toBe('space_forbidden is fine here');

    expect(fn () => $service->edit(
        message: $defaultMsg,
        data: new EditMessageInput(
            body: 'contains global_banned',
            content: MessageDocument::fromPlainText('contains global_banned'),
            expectedRevision: (int) $defaultMsg->revision,
            space: 'default',
        ),
        actor: $actor,
    ))->toThrow(MessageRejectedException::class);
});

it('applies per-space pagination limits and presence.typing_ttl overrides', function (): void {
    $actor = new TestActor('actor-3');
    $defaultChannel = seedSpaceChannel('default', $actor);
    $longformChannel = seedSpaceChannel('longform', $actor);
    $service = app(MessageService::class);

    foreach (['m1', 'm2', 'm3'] as $body) {
        $service->send(new SendMessageInput(
            channelId: (string) $longformChannel->getKey(),
            sender: $actor,
            body: $body,
            space: 'longform',
        ));
    }

    // PaginationQuery accepts limit=150 for longform, rejects limit=150 for default
    $longformReq = Request::create('/api/v1/chatom/channels', 'GET', ['space' => 'longform', 'limit' => '150']);
    $defaultReq = Request::create('/api/v1/chatom/channels', 'GET', ['limit' => '150']);

    expect(PaginationQuery::limit($longformReq))->toBe(150)
        ->and(PaginationQuery::defaultLimit($longformReq))->toBe(2)
        ->and(PaginationQuery::defaultLimit($defaultReq))->toBe(50);

    // HTTP history omits limit -> uses longform default_limit=2
    $headers = ['X-Test-Actor' => 'actor-3'];
    $history = $this->withHeaders($headers)->getJson(
        "/api/v1/chatom/channels/{$longformChannel->getKey()}/messages?space=longform",
    );
    $history->assertStatus(200);
    expect($history->json('data'))->toHaveCount(2);

    // HTTP history with limit=150 succeeds on longform, 422 on default
    $this->withHeaders($headers)->getJson(
        "/api/v1/chatom/channels/{$longformChannel->getKey()}/messages?space=longform&limit=150",
    )->assertStatus(200);

    $this->withHeaders($headers)->getJson(
        "/api/v1/chatom/channels/{$defaultChannel->getKey()}/messages?limit=150",
    )->assertStatus(422);

    // Per-space presence.typing_ttl
    $recordedTtls = [];
    $spyPresence = new class($recordedTtls) implements PresenceStore
    {
        /** @param array<int, int> $ttls */
        public function __construct(public array &$ttls) {}

        public function touch(string $key, int $ttlSeconds): void
        {
            $this->ttls[] = $ttlSeconds;
        }

        public function forget(string $key): void {}

        public function exists(string $key): bool
        {
            return false;
        }

        public function existsMany(array $keys): array
        {
            return [];
        }

        public function keys(string $pattern): array
        {
            return [];
        }

        public function lastTouchedAt(string $key): ?CarbonInterface
        {
            return null;
        }
    };

    app()->instance(PresenceStore::class, $spyPresence);
    $typing = app(TypingService::class);
    $typing->start($longformChannel, $actor);
    $typing->start($defaultChannel, $actor);

    expect($recordedTtls)->toBe([45, 5]);
});

it('rejects invalid and out-of-range per-space settings at compile time', function (array $badSettings, string $expectedFragment): void {
    $providerClass = new class extends ChatSpaceProvider
    {
        /** @var array<string, scalar|array<array-key, mixed>|null> */
        public static array $settingsToTest = [];

        public function space(Space $space): Space
        {
            return $space
                ->id('invalid_space')
                ->tablePrefix('invalid_space')
                ->settings(self::$settingsToTest);
        }
    };
    $providerClass::$settingsToTest = $badSettings;

    expect(fn () => app(DefinitionsLoader::class)->compileWith([
        'chatom.spaces' => [$providerClass::class],
    ]))->toThrow(InvalidConfigurationException::class, $expectedFragment);
})->with([
    'max_content_bytes too small' => [['messages.max_content_bytes' => 100], 'spaces.invalid_space.settings.messages.max_content_bytes'],
    'max_nodes non-int' => [['messages.max_nodes' => 'many'], 'spaces.invalid_space.settings.messages.max_nodes'],
    'max_depth out of range' => [['messages.max_depth' => 65], 'spaces.invalid_space.settings.messages.max_depth'],
    'pagination default > max' => [['pagination.default_limit' => 80, 'pagination.max_limit' => 50], 'spaces.invalid_space.settings.pagination.default_limit'],
    'pagination max out of range' => [['pagination.max_limit' => 1001], 'spaces.invalid_space.settings.pagination.max_limit'],
    'typing_ttl out of range' => [['presence.typing_ttl' => 601], 'spaces.invalid_space.settings.presence.typing_ttl'],
    'blocklist non-list' => [['content_filters.blocklist' => ['a' => 'b']], 'spaces.invalid_space.settings.content_filters.blocklist'],
    'blocklist empty string item' => [['content_filters.blocklist' => ['']], 'spaces.invalid_space.settings.content_filters.blocklist'],
]);
