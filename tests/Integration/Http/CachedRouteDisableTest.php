<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Internal\Http\Controllers\ChannelController;
use Chatom\Configuration\Data\RouteSettings;
use Chatom\Configuration\Internal\Services\DefinitionsLoader;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Forum\Topics\Internal\Http\Controllers\ForumTopicController;
use Chatom\Http\Internal\Bootstrap\HttpBootstrap;
use Chatom\Http\Internal\Routing\HttpRouteCacheDoctor;
use Chatom\Testkit\Internal\Actors\TestActor;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Support\Bootstrap\HostApplication;
use Chatom\Tests\Support\Http\HttpHost;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Routing\CompiledRouteCollection;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

pest()->group('database-free');

afterEach(function (): void {
    foreach (glob(dirname(__DIR__, 3).'/'.HostApplication::ROOT.'/cached-disable-*-'.getmypid()) ?: [] as $directory) {
        (new Filesystem)->deleteDirectory($directory);
    }
});

it('denies a route-cached disabled feature before its controller executes', function (): void {
    $host = HttpHost::create('cached-disable-effective');
    $host->artisan('route:cache');
    $enabled = HttpHost::dispatch($host, '/api/v1/chatom/forum/topics');
    $forumOff = HttpHost::dispatch($host, '/api/v1/chatom/forum/topics', '--disable=chatom.forum.api');
    $coreOff = HttpHost::dispatch($host, '/api/v1/chatom/channels', '--core-off');
    expect($enabled['status'])->toBe(401)
        ->and($forumOff['status'])->toBe(404)
        ->and($coreOff['status'])->toBe(404);
    ConformanceProofControl::verify('tests/Integration/Http/CachedRouteDisableTest.php::denies a route-cached disabled feature before its controller executes', 'cached-route-disable/v1', [
        'enabled_status' => $enabled['status'], 'forum_disabled_status' => $forumOff['status'], 'core_disabled_status' => $coreOff['status'],
        'outcome' => $forumOff['status'] === 404 && $coreOff['status'] === 404 ? 'rejected' : 'accepted', 'diagnostic' => 'disabled route group refused with 404',
    ]);
});

it('refuses stale route fingerprints until route cache rebuild', function (): void {
    $host = HttpHost::create('cached-disable-stale');
    $host->artisan('route:cache');
    $stale = HttpHost::dispatch($host, '/api/v1/chatom/forum/topics', '--prefix=api/v2/chatom');
    expect($stale['status'])->toBe(500)->and($stale['diagnostic'])->toContain('HTTP_ROUTE_CACHE_STALE', 'route:cache', 'restart workers');
    $doctor = HttpHost::dispatch($host, '/api/v1/chatom/forum/topics', '--prefix=api/v2/chatom', '--doctor');
    expect($doctor['findings'][0]['code'])->toBe('HTTP_ROUTE_CACHE_STALE')
        ->and($doctor['findings'][0]['remediation'])->toContain('route:cache', 'restart');
    ConformanceProofControl::verify('tests/Integration/Http/CachedRouteDisableTest.php::refuses stale route fingerprints until route cache rebuild', 'cached-route-stale/v1', [
        'stale_status' => $stale['status'], 'stale_diagnostic' => $stale['diagnostic'],
        'doctor_codes' => array_column($doctor['findings'], 'code'), 'doctor_remediation' => $doctor['findings'][0]['remediation'],
        'outcome' => $stale['status'] === 500 ? 'rejected' : 'accepted', 'diagnostic' => $doctor['findings'][0]['code'],
    ]);
});

it('cannot observe changed raw config in a worker that retains Laravel config cache', function (): void {
    $host = HttpHost::create('cached-disable-config-worker');
    $host->artisan('config:cache');
    $host->artisan('route:cache');
    HttpHost::configure($host, ['disabled_groups' => ['chatom.forum.api']]);
    expect(HttpHost::dispatch($host, '/api/v1/chatom/forum/topics')['status'])->toBe(401);
    $host->artisan('config:clear');
    expect(HttpHost::dispatch($host, '/api/v1/chatom/forum/topics')['status'])->toBe(404);
});

it('refuses pre-metadata compiled routes before controller effects and diagnoses the upgrade', function (array $overrides, string $uri, bool $disabled): void {
    $proofObservations = [];
    $this->withoutExceptionHandling();
    $router = app(Router::class);
    $router->middlewareGroup('api', []);
    $spy = new class
    {
        public int $hits = 0;

        public function index(): Response
        {
            $this->hits++;

            return new Response('controller executed');
        }
    };
    app()->instance(ChannelController::class, $spy);
    app()->instance(ForumTopicController::class, $spy);
    $actors = Mockery::mock(ActorDirectory::class);
    $actors->shouldReceive('authenticate')->andReturn(ActorRef::of('user', 'cache-actor'));
    $actors->shouldReceive('resolve')->andReturn(new TestActor('cache-actor'));
    app()->instance(ActorDirectory::class, $actors);

    // A host may use the same mount prefix, a chatom.* name or the actor middleware separately.
    // None of those alone makes its route a contribution, even with a package controller.
    $hostRoutes = static function () use ($router): void {
        $router->get('/api/v1/chatom/host-health', [ChannelController::class, 'index'])->name('host.health');
        $router->get('/host/named-health', [ChannelController::class, 'index'])->name('chatom.host.health');
        $router->get('/host/protected-health', [ChannelController::class, 'index'])->middleware('chatom.user')->name('host.protected');
    };
    $hostRoutes();
    foreach ($router->getRoutes() as $route) {
        $route->prepareForSerialization();
    }
    // The route cache predating the loader has the same compiled matchers/actions but none of these fields.
    $cache = eval('return '.var_export($router->getRoutes()->compile(), true).';');
    expect($cache['attributes']['chatom.forum.topics.index']['action'])->toHaveKeys(['chatom_group', 'chatom_owner', 'chatom_fingerprint']);
    foreach ($cache['attributes'] as &$attributes) {
        unset($attributes['action']['chatom_group'], $attributes['action']['chatom_owner'], $attributes['action']['chatom_fingerprint']);
    }
    unset($attributes);
    $router->setCompiledRoutes($cache);
    expect($router->getRoutes())->toBeInstanceOf(CompiledRouteCollection::class);
    $definitions = app(DefinitionsLoader::class)->compileWith($overrides);
    app()->instance(RuntimeDefinitions::class, $definitions);
    $settings = $definitions->get(RouteSettings::class);
    app()->instance(RouteSettings::class, $settings);

    expect(ConformanceProofControl::observeException(fn () => $router->dispatch(Request::create($uri)), $proofObservations, 'pre-metadata-dispatch'))
        ->toThrow($disabled ? NotFoundHttpException::class : LogicException::class, $disabled ? null : 'HTTP_ROUTE_CACHE_STALE');
    expect($spy->hits)->toBe(0);
    $hitsAfterRefusal = $spy->hits;
    $findings = HttpRouteCacheDoctor::findings($router, $definitions);
    expect($findings)->toHaveCount(1)
        ->and($findings[0]->code)->toBe('HTTP_ROUTE_CACHE_STALE')
        ->and($findings[0]->remediation)->toContain('config', 'chatom:optimize', 'route:cache', 'restart');
    foreach (['/api/v1/chatom/host-health', '/host/named-health', '/host/protected-health'] as $hostUri) {
        expect($router->dispatch(Request::create($hostUri))->getStatusCode())->toBe(200);
    }
    expect($spy->hits)->toBe(3);

    // Rebuilding with the effective config restores enabled routes and removes only disabled adapters.
    $router->setRoutes(new RouteCollection);
    $hostRoutes();
    HttpBootstrap::boot(app(), dirname(__DIR__, 3).'/packages/core/routes', fn (string $file) => $router->group([], $file));
    foreach ($router->getRoutes() as $route) {
        $route->prepareForSerialization();
    }
    $router->setCompiledRoutes(eval('return '.var_export($router->getRoutes()->compile(), true).';'));
    $rebuiltFindings = HttpRouteCacheDoctor::findings($router, $definitions);
    expect($rebuiltFindings)->toBe([]);
    $before = $spy->hits;

    if ($disabled) {
        expect(ConformanceProofControl::observeException(fn () => $router->dispatch(Request::create($uri)), $proofObservations, 'rebuilt-disabled-dispatch'))->toThrow(NotFoundHttpException::class);
        expect($spy->hits)->toBe($before);
    }
    foreach (['/host/protected-health', ...($settings->enabled && $settings->coreEnabled ? ['/'.$settings->prefix.'/channels'] : []),
        ...($settings->enabled && ! in_array('chatom.forum.api', $settings->disabledGroups, true) ? ['/'.$settings->prefix.'/forum/topics'] : [])] as $enabledUri) {
        $response = $router->dispatch(Request::create($enabledUri));
        expect($response->getStatusCode())->toBe(200, $enabledUri.': '.$response->getContent());
        $before++;
    }
    expect($spy->hits)->toBe($before);
    ConformanceProofControl::verify('tests/Integration/Http/CachedRouteDisableTest.php::refuses pre-metadata compiled routes before controller effects and diagnoses the upgrade', 'cached-route-pre-metadata/v1', [
        ...$proofObservations,
        'hits_after_refusal' => $hitsAfterRefusal,
        'findings' => array_map(static fn ($finding): array => ['code' => $finding->code, 'remediation' => $finding->remediation], $findings),
        'rebuilt_findings' => $rebuiltFindings, 'hits_after_enabled_dispatches' => $spy->hits,
        'outcome' => $proofObservations['pre-metadata-dispatch'] !== null && $findings !== [] ? 'rejected' : 'accepted',
        'diagnostic' => implode("\n", array_column($findings === [] ? [] : array_map(static fn ($finding): array => ['code' => $finding->code], $findings), 'code')),
    ], $this->dataName() === '' ? null : $this->dataName());
})->with([
    'feature disabled' => [['chatom.route.disabled_groups' => ['chatom.forum.api']], '/api/v1/chatom/forum/topics', true],
    'core disabled with explicit headless profile' => [['chatom.route.core_enabled' => false, 'chatom-forum.http.profile' => 'headless'], '/api/v1/chatom/channels', true],
    'master disabled' => [['chatom.route.enabled' => false], '/api/v1/chatom/forum/topics', true],
    'enabled pre-upgrade cache' => [[], '/api/v1/chatom/forum/topics', false],
    'changed mount prefix' => [['chatom.route.prefix' => 'api/v2/chatom'], '/api/v1/chatom/forum/topics', false],
]);
