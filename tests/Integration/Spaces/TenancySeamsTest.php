<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Agents\Contracts\AgentTrigger;
use Chatom\Agents\Internal\Services\AgentInvocationFactory;
use Chatom\Authorization\Internal\Jobs\ReauthorizeScopedWork;
use Chatom\Channels\Data\ChannelId;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Diagnostics\Internal\Services\AboutReport;
use Chatom\Diagnostics\Internal\Services\DoctorReportBuilder;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Notifications\Internal\WakePushRelay;
use Chatom\Realtime\Contracts\ChannelNamer;
use Chatom\Realtime\Contracts\PresenceStore;
use Chatom\Realtime\Internal\Services\PresenceService;
use Chatom\Spaces\Contracts\SpaceSelector;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\TenantKey;
use Chatom\Spaces\Exceptions\TenantContextMismatchException;
use Chatom\Spaces\Internal\InputSpaceSelector;
use Chatom\Spaces\Internal\NullTenantContext;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Actors\TestActor;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Chatom\Tests\Fixtures\Tenancy\HeaderSpaceSelector;
use Chatom\Tests\Fixtures\Tenancy\SwitchableTenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Tenancy-neutral seams: a fake host tenancy library switches the tenant; two tenants holding the same
 * space and channel ids get different cache keys and channel names, a worker running jobs of tenants A, B, A keeps no
 * tenant between them, a job in the wrong tenant fails closed before it reads anything, and a space selector naming an
 * unknown space answers 404 instead of the default space.
 */
uses(RefreshDatabase::class);

const TENANCY_ACTOR = '3c9f2a10-6b7e-4d21-9e11-0000000000aa';

final readonly class TenancySeamsProvider implements ActorProvider
{
    use ProvidesTestActorType;

    public function resolveById(string|int $id): Actor
    {
        return new TestActor((string) $id);
    }

    public function fromRequest(Request $request): ?Actor
    {
        $id = $request->header('X-Chatom-Actor');

        return is_string($id) && $id !== '' ? new TestActor($id) : null;
    }
}

beforeEach(function (): void {
    SwitchableTenantContext::switchTo(null);
    ChatomConfig::set('chatom.actors.providers', [TenancySeamsProvider::class]);
    ChatomConfig::set('chatom.tenancy.context', SwitchableTenantContext::class);
});

afterEach(function (): void {
    SwitchableTenantContext::switchTo(null);
});

/** Run $work inside $tenant, as the host tenancy library would around a request or a job. */
function inTenant(?string $tenant, Closure $work): mixed
{
    SwitchableTenantContext::switchTo($tenant);

    try {
        return $work();
    } finally {
        SwitchableTenantContext::switchTo(null);
    }
}

/** What a queue does to a job between dispatch and the worker. */
function tenancyRoundTrip(object $job): object
{
    return unserialize(serialize($job));
}

function tenancyScopeJob(): ReauthorizeScopedWork
{
    return new ReauthorizeScopedWork([
        'space' => 'default', 'actor_id' => 'user:'.TENANCY_ACTOR,
        'definition_digest' => app(ScopeResolver::class)->digest(), 'channel_id' => null, 'object_id' => null,
    ]);
}

it('binds the defaults when no tenancy library and no selector are configured', function (): void {
    ChatomConfig::set('chatom.tenancy.context', null);

    expect(app(TenantContext::class))->toBeInstanceOf(NullTenantContext::class)
        ->and(app(SpaceSelector::class))->toBeInstanceOf(InputSpaceSelector::class)
        ->and(app(ScopeResolver::class)->cacheKey('slowmode', 'default', 'c-1'))->toContain(':central:');
});

it('keeps the cache keys of two tenants with the same space and channel apart, and never leaves the tenant empty', function (): void {
    $key = static fn (): string => app(ScopeResolver::class)->cacheKey('slowmode', 'default', 'c-1', 'user:1');
    $digest = app(ScopeResolver::class)->digest();

    $a = inTenant('acme', $key);
    $b = inTenant('globex', $key);
    $central = inTenant(null, $key);

    expect($a)->toBe("chatom:slowmode:acme:{$digest}:default:c-1:user:1")
        ->and($b)->toBe("chatom:slowmode:globex:{$digest}:default:c-1:user:1")
        ->and($central)->toBe("chatom:slowmode:central:{$digest}:default:c-1:user:1")
        ->and(inTenant('a.b', $key))->toBe('chatom:slowmode:'.TenantKey::from('a.b')->segment().":{$digest}:default:c-1:user:1")
        ->and(TenantKey::from('a.b')->segment())->not->toContain('.');
});

it('keeps typing state separate for space names containing delimiters and the encoding prefix', function (): void {
    $spaces = new SpaceRegistry([
        'a' => new Space(id: SpaceId::from('a')->value),
        'a:b' => new Space(id: SpaceId::from('a:b')->value),
        '~YTpi' => new Space(id: SpaceId::from('~YTpi')->value),
    ]);
    $scopes = new ScopeResolver($spaces, app(RuntimeDefinitions::class), new NullTenantContext);
    $presence = app(PresenceStore::class);
    $typing = $scopes->cacheKey('typing', 'a:b', '1').':user:reader';
    $presence->touch($typing, 30);

    expect($presence->keys($scopes->cacheKey('typing', 'a:b', '1').':*'))->toBe([$typing])
        ->and($presence->keys($scopes->cacheKey('typing', '~YTpi', '1').':*'))->toBe([])
        ->and($presence->keys($scopes->cacheKey('typing', 'a', 'b:1').':*'))->toBe([]);
});

it('keeps a tenant named central and a tenant with a colon apart from the central context and from each other', function (): void {
    $online = static fn (): string => app(ScopeResolver::class)->actorKey('online', ActorRef::of('user', 'bot:1'));
    $other = static fn (): string => app(ScopeResolver::class)->actorKey('online', ActorRef::of('bot', '1'));

    $keys = [inTenant(null, $online), inTenant('central', $online), inTenant('acme', $other), inTenant('acme:user', $other), inTenant('acme', $online)];

    expect(array_unique($keys))->toHaveCount(5)
        ->and(inTenant(null, $online))->toBe('chatom:online:central:user:bot:1');
});

it('names the realtime channels of two tenants apart and keeps the central names frozen', function (): void {
    $names = static fn (): array => [
        app(ChannelNamer::class)->channel(SpaceId::from('default'), '1'),
        app(ChannelNamer::class)->presence(SpaceId::from('forum'), '1'),
        app(ChannelNamer::class)->user(ActorRef::of('user', '7')),
    ];

    expect(inTenant('acme', $names))->toBe(['chatom.tenant.acme.chatom.channel.1', 'chatom.tenant.acme.chatom.space.forum.channel.1', 'chatom.tenant.acme.chatom.user.user:7'])
        ->and(inTenant('globex', $names))->toBe(['chatom.tenant.globex.chatom.channel.1', 'chatom.tenant.globex.chatom.space.forum.channel.1', 'chatom.tenant.globex.chatom.user.user:7'])
        ->and(inTenant(null, $names))->toBe(['chatom.channel.1', 'chatom.space.forum.channel.1', 'chatom.user.user:7']);
});

it('matches the tenant channel-name vectors the JS client reads', function (): void {
    /** @var array{tenants: list<array{tenant: string, space: string, channel: string, name: string}>, tenant_users: list<array{tenant: string, type: string, id: string, name: string}>} $vectors */
    $vectors = json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/Realtime/channel-names.json'), true, flags: JSON_THROW_ON_ERROR);

    foreach ($vectors['tenants'] as $vector) {
        expect(inTenant($vector['tenant'], static fn (): string => app(ChannelNamer::class)->channel(SpaceId::from($vector['space']), $vector['channel'])))->toBe($vector['name']);
    }

    foreach ($vectors['tenant_users'] as $vector) {
        expect(inTenant($vector['tenant'], static fn (): string => app(ChannelNamer::class)->user(ActorRef::of($vector['type'], $vector['id']))))->toBe($vector['name']);
    }
});

it('keeps the online heartbeat of the same actor in two tenants apart', function (): void {
    $actor = new TestActor(TENANCY_ACTOR);
    inTenant('acme', static fn () => app(PresenceService::class)->heartbeat($actor));

    expect(inTenant('acme', static fn (): bool => app(PresenceService::class)->isOnline($actor)))->toBeTrue()
        ->and(inTenant('globex', static fn (): bool => app(PresenceService::class)->isOnline($actor)))->toBeFalse()
        ->and(inTenant(null, static fn (): bool => app(PresenceService::class)->isOnline($actor)))->toBeFalse()
        ->and(app(PresenceStore::class)->exists(inTenant('acme', static fn (): string => app(ScopeResolver::class)->actorKey('online', ActorRef::of('user', TENANCY_ACTOR)))))->toBeTrue();
});

it('runs the jobs of tenants A, B, A on one worker without carrying a tenant over', function (): void {
    $jobs = [
        ['acme', inTenant('acme', static fn (): object => tenancyRoundTrip(tenancyScopeJob()))],
        ['globex', inTenant('globex', static fn (): object => tenancyRoundTrip(tenancyScopeJob()))],
        ['acme', inTenant('acme', static fn (): object => tenancyRoundTrip(tenancyScopeJob()))],
    ];

    foreach ($jobs as [$tenant, $job]) {
        expect($job->chatomTenant)->toBe($tenant);
        $restored = inTenant($tenant, static fn (): mixed => app()->call([$job, 'handle']));
        expect($restored->identity->spaceId)->toBe('default');
    }
});

it('fails a job closed before any query when it runs in another tenant or without its tenant', function (?string $dispatched, ?string $worker): void {
    $job = inTenant($dispatched, static fn (): object => tenancyRoundTrip(tenancyScopeJob()));
    $queries = [];
    DB::listen(static function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    expect(fn () => inTenant($worker, static fn (): mixed => app()->call([$job, 'handle'])))
        ->toThrow(TenantContextMismatchException::class);
    expect($queries)->toBe([]);
})->with([
    'another tenant' => ['acme', 'globex'],
    'no tenant on the worker' => ['acme', null],
    'a tenant on the worker for a central job' => [null, 'acme'],
]);

it('captures the tenant in every chatom job and keys agent invocations by it', function (): void {
    $trigger = new AgentTrigger(
        space: SpaceId::from('default'),
        channel: ChannelId::from('c-1'),
        message: new MessageView(
            id: MessageId::from('m-1'), channel: ChannelId::from('c-1'), sender: ActorRef::of('user', '1'), type: MessageType::Regular,
            status: MessageStatus::Sent, content: MessageDocument::fromPlainText('hi'), body: 'hi', silent: false, replyTo: null, parent: null,
            reactions: [], clientMessageId: null, position: 1, revision: 1, extraData: null, nodes: [], contributions: [], extra: [],
            editedAt: null, createdAt: new DateTimeImmutable, updatedAt: new DateTimeImmutable,
        ),
        agent: ActorRef::of('agent', 'bot'),
    );
    $aJob = inTenant('acme', static fn (): WakePushRelay => new WakePushRelay('default'));
    $bJob = inTenant('globex', static fn (): WakePushRelay => new WakePushRelay('default'));
    $aKey = inTenant('acme', static fn (): string => app(AgentInvocationFactory::class)->bind($trigger, 'echo')->invocationKey());
    $bKey = inTenant('globex', static fn (): string => app(AgentInvocationFactory::class)->bind($trigger, 'echo')->invocationKey());

    expect($aJob->chatomTenant)->toBe('acme')
        ->and($bJob->chatomTenant)->toBe('globex')
        ->and($aKey)->not->toBe($bKey);
});

it('answers 404 when the space selector names a space that does not exist, never the default space', function (): void {
    ChatomConfig::set('chatom.http.space_selector', HeaderSpaceSelector::class);
    $headers = ['X-Chatom-Actor' => TENANCY_ACTOR];

    $this->getJson(route('chatom.channels.index'), [...$headers, 'X-Chatom-Space' => 'ghost'])
        ->assertNotFound()
        ->assertJsonPath('code', 'unknown_space');
    $this->getJson(route('chatom.channels.index'), $headers)->assertOk();
    // The selector owns the choice: the `space` input is no longer read.
    $this->getJson(route('chatom.channels.index', ['space' => 'ghost']), $headers)->assertOk();
});

it('reports the current tenant in about and doctor', function (): void {
    expect(inTenant('acme', static fn (): ?string => app(AboutReport::class)->toArray()['tenant']))->toBe('acme')
        ->and(inTenant(null, static fn (): ?string => app(AboutReport::class)->toArray()['tenant']))->toBeNull()
        ->and(inTenant('acme', static fn (): mixed => app(DoctorReportBuilder::class)->build()->slices['DOC-CONFIG']['tenant'] ?? null))->toBe('acme');
});

it('never prints a tenant named central like the central context in the about text', function (): void {
    expect(inTenant(null, static fn (): string => app(AboutReport::class)->summary()['Tenant']))->toBe('none')
        ->and(inTenant('central', static fn (): string => app(AboutReport::class)->summary()['Tenant']))->toBe('[central]')
        ->and(inTenant('none', static fn (): string => app(AboutReport::class)->summary()['Tenant']))->toBe('[none]');

    inTenant('central', fn () => $this->artisan('chatom:about')->expectsOutputToContain('[central]')->assertSuccessful()->run());
});
