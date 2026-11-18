<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Http;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Internal\Http\Middleware\ResolveChatomUser;
use Chatom\Configuration\Internal\Services\DefinitionsLoader;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Http\Internal\Routing\HttpRouteCacheDoctor;
use Chatom\Http\RouteContribution;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Plugins\Plugins;
use Chatom\Testkit\Internal\Actors\TestActor;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Chatom\Tests\Support\Bootstrap\HostApplication;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class HttpHost
{
    public static function create(string $name, array $route = [], string $profile = 'standard-ui', bool $pluginEnabled = true): HostApplication
    {
        $host = HostApplication::create($name.'-'.getmypid(), false, ['chatom.forum']);
        self::configure($host, $route, $profile, $pluginEnabled);
        $files = new Filesystem;
        $providers = HostApplication::packageProviders(dirname(__DIR__, 3));
        $providers[] = HttpHostProvider::class;
        $files->put($host->base.'/bootstrap/providers.php', '<?php return '.var_export($providers, true).';');
        // Laravel 13's minimal host does not install an api middleware group itself.
        $bootstrap = $files->get($host->base.'/bootstrap/app.php');
        $files->put($host->base.'/bootstrap/app.php', str_replace('static function (Middleware $middleware): void {}', 'static function (Middleware $middleware): void { $middleware->group("api", []); }', $bootstrap));

        return $host;
    }

    public static function configure(HostApplication $host, array $route, string $profile = 'standard-ui', bool $pluginEnabled = true): void
    {
        file_put_contents($host->base.'/config/chatom.php', '<?php return '.var_export([
            'plugins' => ['disabled' => array_values(array_diff(HostApplication::PACKAGE_IDS, $pluginEnabled ? ['chatom.forum'] : []))],
            'actors' => ['providers' => [HttpHostActorProvider::class], 'user_model' => User::class],
            'route' => $route,
        ], true).';');
        file_put_contents($host->base.'/config/chatom-forum.php', '<?php return '.var_export(['http' => ['profile' => $profile]], true).';');
    }

    public static function names(HostApplication $host): array
    {
        return array_column(json_decode($host->artisan('route:list', '--json'), true, flags: JSON_THROW_ON_ERROR), 'name');
    }

    public static function dispatch(HostApplication $host, string ...$arguments): array
    {
        return json_decode($host->artisan('http:probe', ...$arguments), true, flags: JSON_THROW_ON_ERROR);
    }
}

final class HttpHostProvider extends ServiceProvider
{
    public function register(): void
    {
        HttpCounterPlugin::$root = $this->app->basePath();

        if (is_file(HttpCounterPlugin::$root.'/routes/counter.php')) {
            Plugins::add($this->app, HttpCounterPlugin::class);
        }
    }

    public function boot(): void
    {
        $this->commands([HttpHostProbe::class]);
    }
}

final readonly class HttpHostActorProvider implements ActorProvider
{
    use ProvidesTestActorType;

    public function fromRequest(Request $request): ?Actor
    {
        return $request->header('X-Actor') === 'authenticated' ? $this->resolveById('00000000-0000-7000-8000-000000000001') : null;
    }

    public function resolveById(string|int $id): Actor
    {
        return new TestActor((string) $id);
    }
}

final class HttpCounterController
{
    public function index(): Response
    {
        file_put_contents(base_path('routes/controller-hits'), "hit\n", FILE_APPEND);

        return new Response('hit');
    }
}

final class HttpCounterPlugin implements ChatomExtension, ExtensionPlugin
{
    public static string $root;

    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest('acme.counter', resourceRoot: self::$root.'/resources');
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        $registrar->routeGroup(new RouteContribution('acme.counter.api', self::$root.'/routes/counter.php'));
    }
}

final class HttpHostProbe extends Command
{
    protected $signature = 'http:probe {uri} {--disable=} {--core-off} {--prefix=} {--doctor} {--metadata} {--bad-priority} {--tenant=} {--authenticated}';

    public function handle(Router $router): int
    {
        $this->laravel->make(Kernel::class);

        if ($this->option('bad-priority')) {
            $router->middlewarePriority = [ResolveChatomUser::class, TenantInitializer::class];
        }
        $overrides = [];

        if (is_string($this->option('disable'))) {
            $overrides['chatom.route.disabled_groups'] = [$this->option('disable')];
        }

        if ($this->option('core-off')) {
            $overrides['chatom.route.core_enabled'] = false;
            $overrides['chatom-forum.http.profile'] = 'headless';
        }

        if (is_string($this->option('prefix'))) {
            $overrides['chatom.route.prefix'] = $this->option('prefix');
        }

        if ($overrides !== []) {
            $definitions = $this->laravel->make(DefinitionsLoader::class)->compileWith($overrides);
            $this->laravel->instance(RuntimeDefinitions::class, $definitions);
        }

        if ($this->option('doctor')) {
            $findings = HttpRouteCacheDoctor::findings($router, $this->laravel->make(RuntimeDefinitions::class));
            $this->line(json_encode(['findings' => array_map(fn ($finding): array => $finding->toArray(), $findings)], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        if ($this->option('metadata')) {
            $routes = [];
            foreach ($router->getRoutes() as $route) {
                if (is_string($route->getAction('chatom_group'))) {
                    $routes[$route->getName()] = [$route->getAction('chatom_group'), $route->getAction('chatom_owner'), $route->getAction('chatom_fingerprint'), $router->gatherRouteMiddleware($route)];
                }
            }
            ksort($routes);
            $this->line(json_encode(['routes' => $routes], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        try {
            $server = ['HTTP_ACCEPT' => 'application/json'];

            if ($this->option('authenticated')) {
                $server['HTTP_X_ACTOR'] = 'authenticated';
            }

            if (is_string($this->option('tenant'))) {
                $server['HTTP_X_HOST_TENANT'] = $this->option('tenant');
            }
            $response = $router->dispatch(Request::create((string) $this->argument('uri'), 'GET', server: $server));
            $result = ['status' => $response->getStatusCode(), 'body' => $response->getContent()];
        } catch (Throwable $error) {
            $result = ['status' => $error instanceof HttpExceptionInterface ? $error->getStatusCode() : 500, 'diagnostic' => $error->getMessage()];
        }
        $this->line(json_encode($result, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
