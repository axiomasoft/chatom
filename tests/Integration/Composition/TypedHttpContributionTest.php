<?php

declare(strict_types=1);

use Chatom\Configuration\Data\RouteSettings;
use Chatom\Configuration\Internal\Services\DefinitionsCodec;
use Chatom\Configuration\Internal\Services\DefinitionsLoader;
use Chatom\Http\Internal\Routing\RouteContributionLoader;
use Chatom\Http\RouteContribution;
use Chatom\Plugins\Internal\Compilation\ContributionChecks;
use Chatom\Plugins\Internal\Compilation\HttpCompiler;
use Chatom\Plugins\PluginManifest;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Support\Bootstrap\HostApplication;
use Chatom\Tests\Support\Http\HttpContributionFixture as Fixture;
use Chatom\Tests\Support\Http\HttpFixtureController;
use Chatom\Tests\Support\Http\HttpHost;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;

pest()->group('database-free');

afterEach(function (): void {
    Fixture::cleanup();
    foreach (glob(dirname(__DIR__, 3).'/'.HostApplication::ROOT.'/typed-http-*-'.getmypid()) ?: [] as $directory) {
        (new Filesystem)->deleteDirectory($directory);
    }
});

it('preserves original route defaults and the names URIs actions and middleware baseline', function (): void {
    $settings = app(RouteSettings::class);
    expect([$settings->enabled, $settings->coreEnabled, $settings->disabledGroups])->toBe([true, true, []]);
    $router = app(Router::class);
    $original = $router->getRoutes();
    $baseline = [];
    // Execute the original bootstrap grouping against the unchanged first-party route files.
    $router->setRoutes(new RouteCollection);
    $root = dirname(__DIR__, 3).'/packages';

    try {
        $router->group([], $root.'/core/routes/api.php');
        $router->group(['prefix' => $settings->prefix, 'as' => 'chatom.', 'middleware' => [...$settings->middleware, 'chatom.user']], function (Router $router) use ($root, $settings): void {
            foreach ([$root.'/attachments/routes/api.php', $root.'/forum/routes/api.php', ...array_map(fn ($endpoint): string => $root.'/core/routes/endpoints/'.$endpoint->value.'.php', $settings->endpoints)] as $file) {
                $router->group([], $file);
            }
        });
        foreach ($router->getRoutes() as $route) {
            $baseline[$route->getName()] = [$route->methods(), $route->uri(), $route->getActionName(), $route->gatherMiddleware()];
        }
        ksort($baseline);
    } finally {
        $router->setRoutes($original);
    }
    $routes = [];
    foreach (app(Router::class)->getRoutes() as $route) {
        if (str_starts_with($route->getName() ?? '', 'chatom.')) {
            $routes[$route->getName()] = [$route->methods(), $route->uri(), $route->getActionName(), $route->gatherMiddleware()];
        }
    }
    ksort($routes);
    expect($routes)->toBe($baseline);
    ConformanceProofControl::verify('tests/Integration/Composition/TypedHttpContributionTest.php::preserves original route defaults and the names URIs actions and middleware baseline', 'typed-http-route-baseline/v1', [
        'defaults' => [$settings->enabled, $settings->coreEnabled, $settings->disabledGroups],
        'baseline_count' => count($baseline), 'route_count' => count($routes), 'route_names' => array_keys($routes),
        'baseline_sha256' => hash('sha256', json_encode($baseline, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
        'routes_sha256' => hash('sha256', json_encode($routes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
        'outcome' => $routes === $baseline ? 'accepted' : 'rejected', 'diagnostic' => '',
    ]);
});

it('compiles owner and stable identity and round trips descriptors without resolving handlers', function (): void {
    $file = Fixture::file('');
    $graph = Fixture::compile(new RouteContribution('acme.http.api', $file, 'extra', 'extra.', ['throttle:60,1']));
    $group = $graph->routeGroups[0];
    expect([$group->owner, $group->id, $group->file, $group->uriPrefix, $group->namePrefix, $group->middleware, $group->enabled])
        ->toBe(['acme.http', 'acme.http.api', $file, 'extra', 'extra.', ['throttle:60,1'], true]);
    $codec = new DefinitionsCodec;
    expect($codec->encode($codec->decode($codec->encode($graph))))->toBe($codec->encode($graph));
});

it('retains legacy absolute file grouping without requiring a package resource root', function (): void {
    $file = Fixture::file('Illuminate\\Support\\Facades\\Route::get("legacy-proof", [\\'.HttpFixtureController::class.'::class, "index"])->name("legacy-proof");');
    $legacy = dirname($file).'/resources/../'.basename($file);
    $problems = [];
    $http = (new HttpCompiler(new ContributionChecks($problems)))->compile(['acme.legacy' => [
        'class' => Fixture::class, 'manifest' => new PluginManifest('acme.legacy'), 'declarations' => ['routes' => [$legacy]],
    ]]);
    expect($problems)->toBe([])->and($http['routes'])->toBe([$legacy])->and($http['routeGroups'][0]->legacy)->toBeTrue();
    (new RouteContributionLoader)->load(app(Router::class), $http['routeGroups'], app(RouteSettings::class), 'legacy-proof');
    $route = app(Router::class)->getRoutes()->getByName('chatom.legacy-proof');
    expect($route->uri())->toBe('api/v1/chatom/legacy-proof')->and($route->middleware())->toBe(['api', 'chatom.user']);
});

it('allows disjoint methods and distinct explicit domains', function (): void {
    Fixture::load('Illuminate\\Support\\Facades\\Route::domain("one.example.com")->get("fixture-legal", [\\'.HttpFixtureController::class.'::class, "index"])->name("fixture.distinct1"); Illuminate\\Support\\Facades\\Route::domain("two.example.com")->get("fixture-legal", [\\'.HttpFixtureController::class.'::class, "index"])->name("fixture.distinct2"); Illuminate\\Support\\Facades\\Route::domain("one.example.com")->post("fixture-legal", [\\'.HttpFixtureController::class.'::class, "index"])->name("fixture.distinct3");');
    expect(array_filter(app(Router::class)->getRoutes()->getRoutes(), fn ($route): bool => str_ends_with($route->uri(), 'fixture-legal')))->toHaveCount(3);
});

it('switches core feature and master HTTP independently in a real host', function (): void {
    $host = HttpHost::create('typed-http-flags');
    $observed = [];
    $probe = static function (string $step) use ($host, &$observed): array {
        $names = HttpHost::names($host);
        $chatom = array_values(array_filter($names, static fn (?string $name): bool => str_starts_with($name ?? '', 'chatom.')));
        $observed[$step] = ['core' => in_array('chatom.messages.store', $names, true), 'forum' => in_array('chatom.forum.topics.store', $names, true), 'chatom_routes' => count($chatom)];

        return $names;
    };
    expect($probe('default'))->toContain('chatom.messages.store', 'chatom.forum.topics.store');
    HttpHost::configure($host, ['disabled_groups' => ['chatom.forum.api']]);
    expect($probe('forum_group_disabled'))->toContain('chatom.messages.store')->not->toContain('chatom.forum.topics.store');
    HttpHost::configure($host, ['core_enabled' => false], 'headless');
    expect($probe('core_disabled_headless'))->toContain('chatom.forum.topics.store')->not->toContain('chatom.messages.store');
    HttpHost::configure($host, ['enabled' => false]);
    expect(array_filter($probe('master_disabled'), fn (?string $name): bool => str_starts_with($name ?? '', 'chatom.')))->toBe([]);
    HttpHost::configure($host, [], pluginEnabled: false);
    expect($probe('forum_plugin_disabled'))->toContain('chatom.messages.store')->not->toContain('chatom.forum.topics.store');
    ConformanceProofControl::verify('tests/Integration/Composition/TypedHttpContributionTest.php::switches core feature and master HTTP independently in a real host', 'typed-http-switches/v1', [
        ...$observed, 'outcome' => $observed['master_disabled']['chatom_routes'] === 0 ? 'accepted' : 'rejected', 'diagnostic' => '',
    ]);
});

it('exposes typed route and Forum profile keys in the generated config schema', function (): void {
    $definitions = app(DefinitionsLoader::class)->load();
    $rows = array_column($definitions->schema, null, 'path');
    expect($rows['chatom.route.core_enabled']['default'])->toBeTrue()
        ->and($rows['chatom.route.disabled_groups']['default'])->toBe([])
        ->and($rows['chatom-forum.http.profile']['allowed'])->toBe(['standard-ui', 'headless']);
});
