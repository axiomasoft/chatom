<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Http;

use Chatom\Actors\Internal\Http\Middleware\ResolveChatomUser;
use Chatom\Configuration\Data\RouteSettings;
use Chatom\Http\Internal\Routing\CompiledRouteContribution;
use Chatom\Http\Internal\Routing\RouteContributionLoader;
use Chatom\Http\RouteContribution;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\Internal\CompiledPluginGraph;
use Chatom\Plugins\Internal\PluginGraphCompiler;
use Chatom\Plugins\PluginRegistrar;
use Closure;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\WithoutMiddleware;
use Illuminate\Routing\Router;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;
use Symfony\Component\HttpFoundation\Response;

final class HttpContributionFixture implements ChatomExtension, ExtensionPlugin
{
    /** @var list<RouteContribution> */
    public static array $groups = [];

    public static ?string $root = null;

    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest('acme.http', resourceRoot: self::$root.'/resources');
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        foreach (self::$groups as $group) {
            $registrar->routeGroup($group);
        }
    }

    public static function directory(): string
    {
        $root = dirname(__DIR__, 3).'/var/http-fixture-'.getmypid();
        (new Filesystem)->ensureDirectoryExists($root.'/resources');
        self::$root = $root;

        return $root;
    }

    public static function file(string $code): string
    {
        $path = self::directory().'/routes-'.hash('sha256', $code).'.php';
        file_put_contents($path, '<?php '.$code);

        return $path;
    }

    public static function compile(RouteContribution ...$groups): CompiledPluginGraph
    {
        self::$groups = $groups;

        return (new PluginGraphCompiler)->compile([self::class]);
    }

    public static function load(string $code, ?RouteSettings $settings = null): void
    {
        $router = app(Router::class);
        $router->aliasMiddleware('context-alias', ResolveChatomUser::class);
        (new RouteContributionLoader)->load($router, [new CompiledRouteContribution('acme.http', 'acme.http.api', self::file($code))], $settings ?? app(RouteSettings::class), 'fixture');
    }

    public static function cleanup(): void
    {
        if (self::$root !== null) {
            (new Filesystem)->deleteDirectory(self::$root);
        }
        self::$groups = [];
        self::$root = null;
    }
}

final class HttpFixtureController
{
    public function index(): Response
    {
        return new Response('protected');
    }
}

final class OtherHttpFixture implements ChatomExtension, ExtensionPlugin
{
    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest('acme.other', resourceRoot: HttpContributionFixture::$root.'/resources');
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        $registrar->routeGroup(new RouteContribution('acme.other.api', HttpContributionFixture::$groups[0]->file));
    }
}

#[WithoutMiddleware('context-alias')]
final class ExcludedContextController
{
    public function index(): Response
    {
        return new Response('must never run');
    }
}

final class TenantInitializer
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set('host_tenant', $request->header('X-Host-Tenant'));

        if ($request->attributes->get('host_tenant') === null) {
            return new Response('tenant required', 403);
        }

        return $next($request);
    }
}
