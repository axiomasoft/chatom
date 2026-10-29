<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Internal\Jobs\ReauthorizeScopedWork;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Chatom;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\Topics\Internal\Data\CreateTopicCommand;
use Chatom\Http\Internal\Bootstrap\HttpBootstrap;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Data\ViewerMessageHistory;
use Chatom\Operations\Contracts\Operations;
use Chatom\Spaces\Contracts\SpaceSelector;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Exceptions\TenantContextMismatchException;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Testkit\Internal\Actors\TestActor;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Fixtures\Tenancy\SwitchableTenantContext;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Process\Process;

// The host switches tenant PDOs; keep each test isolated without an outer framework transaction.
uses(DatabaseMigrations::class);

final class HttpContextActorProvider implements ActorProvider
{
    use ProvidesTestActorType;

    public static array $lookups = [];

    public function fromRequest(Request $request): ?Actor
    {
        self::$lookups[] = ['authenticate', app(TenantContext::class)->current()?->value];
        $id = $request->header('X-Chatom-Actor');

        return is_string($id) && $id !== '' ? new TestActor($id) : null;
    }

    public function resolveById(string|int $id): Actor
    {
        self::$lookups[] = ['resolve', app(TenantContext::class)->current()?->value, (string) $id];

        return new TestActor((string) $id);
    }
}

final class HttpRequiredTenant
{
    /** Host-owned PDO switching for the isolated two-tenant SQLite fixture. */
    public static array $databases = [];

    public function handle(Request $request, Closure $next): Response
    {
        $tenant = $request->header('X-Host-Tenant');
        SwitchableTenantContext::switchTo(is_string($tenant) ? $tenant : null);
        $connection = DB::connection();
        $previous = $connection->getPdo();

        if (isset(self::$databases[$tenant])) {
            $connection->setPdo(self::$databases[$tenant]);
        }

        try {
            if (app(TenantContext::class)->current() === null) {
                return new Response('tenant required', 403);
            }

            return $next($request);
        } finally {
            if (isset(self::$databases[$tenant])) {
                $connection->setPdo($previous);
            }
            SwitchableTenantContext::switchTo(null);
        }
    }
}

final class HttpServerSpace implements SpaceSelector
{
    public function select(Request $request): ?string
    {
        return $request->header('X-Host-Space', 'default');
    }
}

final class HostPostAdapter
{
    public function store(Request $request, string $channel): Response
    {
        $actor = app(ActorDirectory::class)->refOf($request->attributes->get('chatom_user'));
        $space = SpaceId::from(app(SpaceSelector::class)->select($request) ?? 'default');
        $result = app(Messages::class)->send(SendMessage::text(ChannelId::from($channel), $actor, (string) $request->input('body'), $space));

        return response()->json(['id' => $result->message->id->value, 'sender' => $result->message->sender->id], 201);
    }

    public function index(Request $request, string $channel): Response
    {
        $viewer = app(ActorDirectory::class)->refOf($request->attributes->get('chatom_user'));
        $page = app(ViewerMessageReader::class)->history(new ViewerMessageHistory(SpaceId::from(app(SpaceSelector::class)->select($request) ?? 'default'), ChannelId::from($channel), $viewer));

        return response()->json(['bodies' => array_map(fn ($message): string => $message->body, $page->items)]);
    }
}

beforeEach(function (): void {
    HttpRequiredTenant::$databases = [];
    HttpContextActorProvider::$lookups = [];
    SwitchableTenantContext::switchTo(null);
    ChatomConfig::override([
        'chatom.actors.providers' => [HttpContextActorProvider::class],
        'chatom.tenancy.context' => SwitchableTenantContext::class,
        'chatom.http.space_selector' => HttpServerSpace::class,
        'chatom.route.middleware' => ['api', HttpRequiredTenant::class],
    ]);
    $router = app(Router::class);
    $router->setRoutes(new RouteCollection);
    HttpBootstrap::boot(app(), dirname(__DIR__, 3).'/packages/core/routes', fn (string $file) => $router->group([], $file));
});

afterEach(function (): void {
    HttpRequiredTenant::$databases = [];
    SwitchableTenantContext::switchTo(null);
});

it('requires the host tenant before any actor lookup and returns 401 without authentication', function (): void {
    $this->getJson(route('chatom.channels.index'))->assertForbidden();
    expect(HttpContextActorProvider::$lookups)->toBe([]);
    $this->getJson(route('chatom.channels.index'), ['X-Host-Tenant' => 'tenant-a'])->assertUnauthorized();
    expect(HttpContextActorProvider::$lookups)->toBe([['authenticate', 'tenant-a']])
        ->and(app(TenantContext::class)->current())->toBeNull();
});

it('takes actor and space from server context and denies unauthorized reads and writes', function (): void {
    $owner = '00000000-0000-7000-8000-000000000001';
    $outsider = '00000000-0000-7000-8000-000000000002';
    $channel = app(Chatom::class)->channels()->create(new CreateChannel('messaging', ActorRef::of('user', $owner)));
    $url = route('chatom.messages.store', ['channel' => $channel->id->value]);
    $this->postJson($url, ['body' => 'forged', 'sender_id' => $owner], ['X-Host-Tenant' => 'tenant-a', 'X-Chatom-Actor' => $outsider])->assertUnprocessable();
    $this->postJson($url, ['body' => 'unauthorized'], ['X-Host-Tenant' => 'tenant-a', 'X-Chatom-Actor' => $outsider])->assertNotFound();
    $this->getJson(route('chatom.messages.index', ['channel' => $channel->id->value]), ['X-Host-Tenant' => 'tenant-a', 'X-Chatom-Actor' => $outsider])->assertNotFound();
    $this->postJson($url, ['body' => 'forged', 'sender_id' => $outsider], ['X-Host-Tenant' => 'tenant-a', 'X-Chatom-Actor' => $owner])->assertUnprocessable();
    $sent = $this->postJson($url.'?space=forum', ['body' => 'safe'], ['X-Host-Tenant' => 'tenant-a', 'X-Chatom-Actor' => $owner])->assertCreated();
    $this->assertDatabaseHas('chatom_messages', ['id' => $sent->json('data.id'), 'sender_id' => $owner, 'body' => 'safe']);
    $this->assertDatabaseCount('chatom_messages', 1);
    expect(app(TenantContext::class)->current())->toBeNull();
});

it('isolates sequential tenant actor space requests and scoped jobs on the same application', function (): void {
    $actor = '00000000-0000-7000-8000-000000000001';
    foreach ([['tenant-a', 'default'], ['tenant-b', 'forum'], ['tenant-a', 'default']] as [$tenant, $space]) {
        $this->getJson(route('chatom.channels.index'), ['X-Host-Tenant' => $tenant, 'X-Host-Space' => $space, 'X-Chatom-Actor' => $actor])->assertOk();
        expect(app(TenantContext::class)->current())->toBeNull();
        app()->forgetScopedInstances();
    }
    expect(array_values(array_filter(HttpContextActorProvider::$lookups, fn (array $entry): bool => $entry[0] === 'authenticate')))
        ->toBe([['authenticate', 'tenant-a'], ['authenticate', 'tenant-b'], ['authenticate', 'tenant-a']]);
    SwitchableTenantContext::switchTo('tenant-a');
    $job = unserialize(serialize(new ReauthorizeScopedWork(['space' => 'default', 'actor_id' => 'user:'.$actor, 'definition_digest' => app(ScopeResolver::class)->digest(), 'channel_id' => null, 'object_id' => null])));
    SwitchableTenantContext::switchTo('tenant-b');
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    expect(fn () => app()->call([$job, 'handle']))->toThrow(TenantContextMismatchException::class);
    expect($queries)->toBe([]);
    SwitchableTenantContext::switchTo('tenant-a');
    expect(app()->call([$job, 'handle'])->identity->spaceId)->toBe('default');
});

it('supports explicit headless Forum with a protected host post adapter and viewer reads', function (): void {
    ChatomConfig::override(['chatom.route.core_enabled' => false, 'chatom-forum.http.profile' => 'headless']);
    $router = app(Router::class);
    $router->setRoutes(new RouteCollection);
    HttpBootstrap::boot(app(), dirname(__DIR__, 3).'/packages/core/routes', fn (string $file) => $router->group([], $file));
    expect($router->getRoutes()->getByName('chatom.messages.store'))->toBeNull()
        ->and($router->getRoutes()->getByName('chatom.forum.topics.store'))->not->toBeNull();
    $router->post('/host/channels/{channel}/posts', [HostPostAdapter::class, 'store'])->middleware([HttpRequiredTenant::class, 'chatom.user']);
    $router->get('/host/channels/{channel}/posts', [HostPostAdapter::class, 'index'])->middleware([HttpRequiredTenant::class, 'chatom.user']);
    $actor = '00000000-0000-7000-8000-000000000001';
    $channel = app(Chatom::class)->channels()->create(new CreateChannel('forum_topic', ActorRef::of('user', $actor), SpaceId::from('forum')));
    $url = '/host/channels/'.$channel->id->value.'/posts';
    $headers = ['X-Host-Tenant' => 'tenant-a', 'X-Host-Space' => 'forum', 'X-Chatom-Actor' => $actor];
    $this->postJson($url, ['body' => 'headless'])->assertForbidden();
    $this->postJson($url, ['body' => 'headless'], $headers)->assertCreated()->assertJsonPath('sender', $actor);
    $this->getJson($url, $headers)->assertOk()->assertJsonPath('bodies', ['headless']);
});

it('keeps Forum owner operations available when only its HTTP group is disabled', function (): void {
    ChatomConfig::set('chatom.route.disabled_groups', ['chatom.forum.api']);
    $router = app(Router::class);
    $router->setRoutes(new RouteCollection);
    HttpBootstrap::boot(app(), dirname(__DIR__, 3).'/packages/core/routes', fn (string $file) => $router->group([], $file));
    expect($router->getRoutes()->getByName('chatom.forum.topics.store'))->toBeNull()
        ->and($router->getRoutes()->getByName('chatom.messages.store'))->not->toBeNull();
    $actor = new TestActor('00000000-0000-7000-8000-000000000001');
    app(Operations::class)->run('forum.create-topic', SpaceId::from('forum'), ActorRef::of('user', $actor->getChatomId()),
        new CreateTopicCommand('Headless operation', $actor, body: 'still available'));
    $this->assertDatabaseHas('chatom_forum_channels', ['name' => 'Headless operation']);
    $this->assertDatabaseCount('chatom_forum_topics', 1);
    ConformanceProofControl::verify('tests/Integration/Composition/HttpContributionContextTest.php::keeps Forum owner operations available when only its HTTP group is disabled', 'http-forum-owner-operations/v1', [
        'forum_http_route_registered' => $router->getRoutes()->getByName('chatom.forum.topics.store') !== null,
        'core_http_route_registered' => $router->getRoutes()->getByName('chatom.messages.store') !== null,
        'forum_channel_names' => DB::table('chatom_forum_channels')->pluck('name')->all(),
        'forum_topic_count' => DB::table('chatom_forum_topics')->count(),
        'outcome' => DB::table('chatom_forum_topics')->count() === 1 && $router->getRoutes()->getByName('chatom.forum.topics.store') === null ? 'accepted' : 'rejected', 'diagnostic' => '',
    ]);
});

it('reads the same subject and actor IDs only from the initialized host tenant database', function (): void {
    if (DB::connection()->getDriverName() !== 'sqlite') {
        // The host-switch fixture owns two SQLite :memory: databases even in an enclosing server-engine suite.
        $process = new Process([PHP_BINARY, 'vendor/bin/pest', __FILE__, '--filter=reads the same subject and actor IDs', '--colors=never'], dirname(__DIR__, 3), [
            'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'CHATOM_TEST_FORUM_CONNECTION' => false, 'CHATOM_TEST_FORUM_DATABASE' => false,
        ]);
        $process->setTimeout(120);
        $process->run();
        expect($process->getExitCode())->toBe(0, $process->getOutput().$process->getErrorOutput());

        return;
    }
    $actor = '00000000-0000-7000-8000-000000000001';
    $channel = app(Chatom::class)->channels()->create(new CreateChannel('messaging', ActorRef::of('user', $actor), name: 'fixture'));
    $connection = DB::connection();
    // Test-owned tenant databases, separate from the Testbench transaction. Core never chooses the tenant.
    $schema = $connection->select("select sql from sqlite_master where sql is not null and name not like 'sqlite_%' order by type = 'index'");
    $channelRow = (array) $connection->table('chatom_channels')->where('id', $channel->id->value)->first();
    $members = $connection->table('chatom_members')->where('channel_id', $channel->id->value)->get();
    foreach (['tenant-a', 'tenant-b'] as $tenant) {
        $pdo = new PDO('sqlite::memory:');
        foreach ($schema as $ddl) {
            $pdo->exec($ddl->sql);
        }
        $tenantConnection = new SQLiteConnection($pdo);
        $tenantConnection->table('chatom_channels')->insert([...$channelRow, 'name' => $tenant]);
        foreach ($members as $member) {
            $tenantConnection->table('chatom_members')->insert((array) $member);
        }
        HttpRequiredTenant::$databases[$tenant] = $pdo;
    }
    $requests = [];
    foreach (['tenant-a', 'tenant-b', 'tenant-a'] as $tenant) {
        $member = $this->getJson(route('chatom.channels.show', ['channel' => $channel->id->value]), ['X-Host-Tenant' => $tenant, 'X-Chatom-Actor' => $actor])
            ->assertOk()->assertJsonPath('data.name', $tenant);
        $outsider = $this->getJson(route('chatom.channels.show', ['channel' => $channel->id->value]), ['X-Host-Tenant' => $tenant, 'X-Chatom-Actor' => '00000000-0000-7000-8000-000000000002'])->assertNotFound();
        expect(app(TenantContext::class)->current())->toBeNull();
        $requests[] = ['tenant' => $tenant, 'member_status' => $member->getStatusCode(), 'channel_name' => $member->json('data.name'),
            'outsider_status' => $outsider->getStatusCode(), 'tenant_after' => app(TenantContext::class)->current()?->value];
    }
    ConformanceProofControl::verify('tests/Integration/Composition/HttpContributionContextTest.php::reads the same subject and actor IDs only from the initialized host tenant database', 'http-tenant-database/v1', [
        'requests' => $requests, 'tenant_databases' => array_keys(HttpRequiredTenant::$databases),
        'outcome' => array_unique(array_column($requests, 'member_status')) === [200] ? 'accepted' : 'rejected', 'diagnostic' => '',
    ]);
});
