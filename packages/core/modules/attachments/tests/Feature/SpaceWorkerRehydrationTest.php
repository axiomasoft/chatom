<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Internal\Http\Middleware\ResolveChatomUser;
use Chatom\Authorization\Internal\Jobs\ReauthorizeScopedWork;
use Chatom\Authorization\Internal\Policies\SpacePolicyResolver;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Chatom;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Exceptions\NotAMemberException;
use Chatom\Members\Models\ChannelMember;
use Chatom\Spaces\Exceptions\StaleScopeException;
use Chatom\Spaces\Exceptions\UnknownSpaceException;
use Chatom\Spaces\Internal\Data\RestoredScope;
use Chatom\Spaces\Internal\Data\ScopeIdentity;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Spaces\Internal\Services\ScopeRehydrator;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Chatom\Testkit\Internal\Services\IsolatedSpaceDatabase;
use Chatom\Testkit\SchemaFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

uses(RefreshDatabase::class);

afterEach(function (): void {
    IsolatedSpaceDatabase::tearDown();
});

function scopeWorkActor(string|int $id): Actor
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

            return $id === null || $id === '' ? null : scopeWorkActor($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            if ((string) $id === 'missing-actor') {
                return null;
            }

            return scopeWorkActor($id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);
});

function scopeWorkRun(array $payload): RestoredScope
{
    return (new ReauthorizeScopedWork($payload))->handle(
        app(ScopeRehydrator::class),
        app(ChannelRepository::class),
        app(SpacePolicyResolver::class),
    );
}

function scopeWorkDefaultChannel(string|int $actorId): Channel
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

it('rehydrates serialized scope from ids and the definition digest', function (): void {
    $actorId = 'aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa';
    $channel = scopeWorkDefaultChannel($actorId);
    $scopes = app(ScopeResolver::class);
    $identity = $scopes->identity(
        spaceId: 'default',
        actorId: ActorRef::of('user', $actorId),
        channelId: (string) $channel->getKey(),
    );

    $restored = app(ScopeRehydrator::class)->restore($identity);

    expect($restored->identity->spaceId)->toBe('default')
        ->and($restored->identity->actorId)->toBe('user:'.$actorId)
        ->and($restored->identity->definitionDigest)->toBe($scopes->digest())
        ->and($restored->space->getId())->toBe('default')
        ->and((string) $restored->actor->getChatomId())->toBe($actorId);
});

it('fails closed when the serialized digest does not match', function (): void {
    $payload = app(ScopeResolver::class)->identity(
        spaceId: 'default',
        actorId: ActorRef::of('user', 'aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa'),
    )->toArray();
    $payload['definition_digest'] = 'deadbeef';

    expect(fn () => app(ScopeRehydrator::class)->restoreFromArray($payload))
        ->toThrow(StaleScopeException::class, 'Serialized chatom scope does not match the compiled definition digest.');
});

it('fails closed when serialized scope is missing required fields', function (): void {
    expect(fn () => ScopeIdentity::fromArray([]))
        ->toThrow(StaleScopeException::class);
});

it('fails closed when the serialized actor cannot be resolved', function (): void {
    $identity = app(ScopeResolver::class)->identity(
        spaceId: 'default',
        actorId: ActorRef::of('user', 'missing-actor'),
    );

    expect(fn () => app(ScopeRehydrator::class)->restore($identity))
        ->toThrow(StaleScopeException::class, 'Unknown chatom actor [user:missing-actor].');
});

it('re-authorizes a job against the reloaded channel', function (): void {
    $actorId = 'aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa';
    $channel = scopeWorkDefaultChannel($actorId);
    $identity = app(ScopeResolver::class)->identity(
        spaceId: 'default',
        actorId: ActorRef::of('user', $actorId),
        channelId: (string) $channel->getKey(),
    );

    $restored = scopeWorkRun($identity->toArray());

    expect($restored->identity->channelId)->toBe((string) $channel->getKey())
        ->and((string) $restored->actor->getChatomId())->toBe($actorId);
});

it('403s a job whose reloaded actor is not a member', function (): void {
    $owner = 'aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa';
    $outsider = 'cccccccc-cccc-7ccc-cccc-cccccccccccc';
    $channel = scopeWorkDefaultChannel($owner);
    $identity = app(ScopeResolver::class)->identity(
        spaceId: 'default',
        actorId: ActorRef::of('user', $outsider),
        channelId: (string) $channel->getKey(),
    );

    expect(fn () => scopeWorkRun($identity->toArray()))
        ->toThrow(NotAMemberException::class);
});

it('does not keep a prior actor from leftover request state', function (): void {
    $first = 'aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa';
    $second = 'cccccccc-cccc-7ccc-cccc-cccccccccccc';
    request()->attributes->set(ResolveChatomUser::ATTRIBUTE, scopeWorkActor($first));

    $restored = app(ScopeRehydrator::class)->restore(
        app(ScopeResolver::class)->identity(spaceId: 'default', actorId: ActorRef::of('user', $second)),
    );

    expect((string) $restored->actor->getChatomId())->toBe($second)
        ->and((string) request()->attributes->get(ResolveChatomUser::ATTRIBUTE)->getChatomId())->toBe($first);
});

it('fails closed when a queued payload names an unknown space', function (): void {
    $payload = app(ScopeResolver::class)->identity(
        spaceId: 'default',
        actorId: ActorRef::of('user', 'aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa'),
    )->toArray();
    $payload['space'] = 'ghost';

    expect(fn () => scopeWorkRun($payload))
        ->toThrow(UnknownSpaceException::class);
});

it('404s a job that carries an overlapping id for the wrong space', function (): void {
    IsolatedSpaceDatabase::register('work_alpha');
    IsolatedSpaceDatabase::register('work_beta');

    $alpha = (new Space)
        ->id('alpha')->tablePrefix('chatom')
        ->connection('work_alpha')
        ->channelType('messaging')
        ->models([
            'channel' => ScopeWorkAlphaChannel::class,
            'member' => ScopeWorkAlphaMember::class,
            'message' => ScopeWorkAlphaMessage::class,
            'attachment' => ScopeWorkAlphaAttachment::class,
        ]);
    $beta = (new Space)
        ->id('beta')->tablePrefix('chatom')
        ->connection('work_beta')
        ->channelType('messaging')
        ->models([
            'channel' => ScopeWorkBetaChannel::class,
            'member' => ScopeWorkBetaMember::class,
            'message' => ScopeWorkBetaMessage::class,
            'attachment' => ScopeWorkBetaAttachment::class,
        ]);

    $registry = new SpaceRegistry;
    $registry = spaceRegistryFixture($registry, (new Space)->id('default')->channelType('messaging'));
    $registry = spaceRegistryFixture($registry, $alpha);
    $registry = spaceRegistryFixture($registry, $beta);
    app()->instance(SpaceRegistry::class, $registry);
    app()->forgetInstance(Chatom::class);

    $alpha = $registry->get('alpha');
    $beta = $registry->get('beta');
    (new SchemaFixtures)->migrate($alpha);
    (new SchemaFixtures)->migrate($beta);

    $actorId = 'aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa';
    $channelId = 'bbbbbbbb-bbbb-7bbb-bbbb-bbbbbbbbbbbb';

    ScopeWorkAlphaChannel::query()->create([
        'id' => $channelId,
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => $actorId,
    ]);
    ScopeWorkAlphaMember::query()->create([
        'channel_id' => $channelId,
        'actor_type' => 'user', 'actor_id' => $actorId,
        'channel_role' => MemberRole::Owner,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    $identity = app(ScopeResolver::class)->identity(
        spaceId: 'beta',
        actorId: ActorRef::of('user', $actorId),
        channelId: $channelId,
    );

    expect(fn () => scopeWorkRun($identity->toArray()))
        ->toThrow(ChannelNotFoundException::class, "Unknown chatom channel [{$channelId}].");
});
