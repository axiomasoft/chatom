<?php

declare(strict_types=1);

use Chatom\Authorization\Internal\SenderAuthorization;
use Chatom\Capabilities\Contracts\Capabilities;
use Chatom\Capabilities\Internal\CapabilityRegistry;
use Chatom\ChatManager;
use Chatom\Chatom;
use Chatom\ChatomServiceProvider;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Forum\ForumServiceProvider;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Support\Bootstrap\HostApplication;
use Illuminate\Config\Repository;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\ServiceProvider;

pest()->group('database-free');

function assemblyBareApplication(): Application
{
    $root = dirname(__DIR__, 3);
    $app = new Application($root);
    $app->singleton('config', static fn (): Repository => new Repository([
        'app' => ['env' => 'testing'],
    ]));

    return $app;
}

function assemblyRegisterTouchesRuntime(ServiceProvider $provider, Application $app): bool
{
    $provider->register();

    return $app->resolved(RuntimeDefinitions::class) || $app->resolved('db') || $app->resolved('router');
}

/**
 * @param  array<string, mixed>  $probe
 * @return array<string, mixed>
 */
function assemblyRegisteredProbe(array $probe): array
{
    unset($probe['config_cached'], $probe['routes_cached'], $probe['definitions']);

    return $probe;
}

/**
 * @param  list<class-string>  $providers
 */
function assemblyLifecycleHost(string $case, array $providers): HostApplication
{
    $host = HostApplication::create($case.'-'.getmypid(), false, HostApplication::PACKAGE_IDS);
    (new Filesystem)->put(
        $host->base.'/bootstrap/providers.php',
        '<?php return '.var_export($providers, true).";\n",
    );

    return $host;
}

afterEach(function (): void {
    foreach (glob(dirname(__DIR__, 3).'/'.HostApplication::ROOT.'/*-'.getmypid()) ?: [] as $directory) {
        (new Filesystem)->deleteDirectory($directory);
    }
});

it('registers without compiling definitions, opening a database, or loading routes', function (): void {
    $app = assemblyBareApplication();
    $provider = new ChatomServiceProvider($app);

    $touches = assemblyRegisterTouchesRuntime($provider, $app);

    expect($touches)->toBeFalse()
        ->and($app->bound(RuntimeDefinitions::class))->toBeTrue()
        ->and($app->resolved('router'))->toBeFalse()
        ->and($app->resolved('db'))->toBeFalse();
    ConformanceProofControl::verify('tests/Integration/Composition/ProviderLifecycleContractTest.php::registers without compiling definitions, opening a database, or loading routes', 'provider-lifecycle-register/v1', [
        'touches_runtime' => $touches, 'definitions_bound' => $app->bound(RuntimeDefinitions::class),
        'definitions_resolved' => $app->resolved(RuntimeDefinitions::class), 'router_resolved' => $app->resolved('router'), 'db_resolved' => $app->resolved('db'),
        'outcome' => $touches ? 'rejected' : 'accepted', 'diagnostic' => '',
    ]);
});

it('detects a register method that compiles definitions', function (): void {
    $proofObservations = [];
    $app = assemblyBareApplication();
    $app->singleton(RuntimeDefinitions::class, static fn (): RuntimeDefinitions => throw new LogicException('definitions compiled'));
    $provider = new class($app) extends ServiceProvider
    {
        public function register(): void
        {
            $this->app->make(RuntimeDefinitions::class);
        }
    };

    expect(ConformanceProofControl::observeException(fn () => assemblyRegisterTouchesRuntime($provider, $app), $proofObservations, 'attempt-1'))->toThrow(LogicException::class, 'definitions compiled');
    ConformanceProofControl::verifyExceptions('tests/Integration/Composition/ProviderLifecycleContractTest.php::detects a register method that compiles definitions', 'owning-detector-exceptions/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

it('resets scoped chat manager, facade and sender authorization', function (): void {
    $manager = app(ChatManager::class);
    $facade = app(Chatom::class);
    $authorization = app(SenderAuthorization::class);
    $definitions = app(RuntimeDefinitions::class);
    $capabilities = app(Capabilities::class);
    $registry = app(CapabilityRegistry::class);

    app()->forgetScopedInstances();

    expect(app(ChatManager::class))->not->toBe($manager)
        ->and(app(Chatom::class))->not->toBe($facade)
        ->and(app(SenderAuthorization::class))->not->toBe($authorization)
        ->and(app(RuntimeDefinitions::class))->toBe($definitions)
        ->and(app(Capabilities::class))->toBe($capabilities)
        ->and(app(CapabilityRegistry::class))->toBe($registry)
        ->and(app()->isShared(ChatManager::class))->toBeTrue()
        ->and(app()->isShared(RuntimeDefinitions::class))->toBeTrue();
});

it('keeps one node registry for a definitions snapshot and replaces it when that snapshot is forgotten', function (): void {
    $definitions = app(RuntimeDefinitions::class);
    $registry = app(NodeRegistry::class);

    $stableRegistry = app(NodeRegistry::class);
    $stableDefinitions = app(RuntimeDefinitions::class);

    expect(app(NodeRegistry::class))->toBe($registry)
        ->and(app(RuntimeDefinitions::class))->toBe($definitions);

    app()->forgetInstance(RuntimeDefinitions::class);

    $replacedDefinitions = app(RuntimeDefinitions::class);
    $replacedRegistry = app(NodeRegistry::class);

    expect(app(RuntimeDefinitions::class))->not->toBe($definitions)
        ->and(app(NodeRegistry::class))->not->toBe($registry);
    ConformanceProofControl::verify('tests/Integration/Composition/ProviderLifecycleContractTest.php::keeps one node registry for a definitions snapshot and replaces it when that snapshot is forgotten', 'provider-lifecycle-node-registry/v1', [
        'registry_reused' => $stableRegistry === $registry, 'definitions_reused' => $stableDefinitions === $definitions,
        'definitions_replaced' => $replacedDefinitions !== $definitions, 'registry_replaced' => $replacedRegistry !== $registry,
        'registry_follows_definitions' => $replacedRegistry === app(NodeRegistry::class) && $replacedDefinitions === app(RuntimeDefinitions::class),
        'outcome' => $stableRegistry === $registry && $replacedRegistry !== $registry ? 'accepted' : 'rejected', 'diagnostic' => '',
    ]);
});

it('keeps cold and warm hosts and provider order on the same registered surface', function (): void {
    $coreFirst = assemblyLifecycleHost('assembly-core-first', [ChatomServiceProvider::class, ForumServiceProvider::class]);
    $uncached = $coreFirst->probe();
    $coreFirst->artisan('optimize');
    $cached = $coreFirst->probe();
    $forumFirst = assemblyLifecycleHost('assembly-forum-first', [ForumServiceProvider::class, ChatomServiceProvider::class]);

    expect([$uncached['config_cached'], $uncached['routes_cached'], $uncached['definitions']])->toBe([false, false, null])
        ->and([$cached['config_cached'], $cached['routes_cached']])->toBe([true, true])
        ->and($cached['definitions'])->toBeString()
        ->and(assemblyRegisteredProbe($cached))->toBe(assemblyRegisteredProbe($uncached))
        ->and(assemblyRegisteredProbe($forumFirst->probe()))->toBe(assemblyRegisteredProbe($uncached))
        ->and($uncached['graph'])->toContain('chatom.forum')
        ->and(array_keys(Artisan::all()))->toContain('chatom:forum:rerank');
});
