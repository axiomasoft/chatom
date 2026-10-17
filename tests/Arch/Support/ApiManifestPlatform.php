<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Support;

use Chatom\Configuration\Data\RouteSettings;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use ReflectionClass;
use RuntimeException;

final class ApiManifestPlatform
{
    /** @return array<string, array<string, mixed>> */
    public static function collect(Application $app, string $root): array
    {
        $app->make(Kernel::class)->bootstrap();
        $out = [];

        foreach (array_keys(ApiSurface::fromRoot($root)->types()) as $type) {
            $package = self::packageOfClass($type);
            $out[$package] ??= [];
        }

        $catalogue = OwnersCatalogue::fromRoot($root);

        foreach (array_keys($out) as $package) {
            $directory = $catalogue->units()[$package]['dir'] ?? throw new RuntimeException("Unit [{$package}] is not in the ownership catalogue.");
            $json = json_decode((string) file_get_contents($catalogue->composerManifestOf($package)), true, flags: JSON_THROW_ON_ERROR);
            $out[$package]['composer'] = $json['name'];
            $out[$package]['providers'] = $json['extra']['laravel']['providers'] ?? [];

            foreach (glob($directory.'/config/*.php') ?: [] as $file) {
                $key = basename($file, '.php');
                $flat = [];
                self::flatten($key, $app['config']->get($key, []), $flat);
                ksort($flat);
                $out[$package]['config'] = [...($out[$package]['config'] ?? []), ...$flat];
            }
        }

        foreach (self::routes($app) as $row) {
            $package = self::packageOfClass($row['controller']);
            $out[$package]['routes'][] = ['name' => $row['name'], 'method' => $row['method'], 'uri' => $row['uri']];
        }

        foreach (self::commands($app) as $row) {
            $package = self::packageOfClass($row['class']);
            $out[$package]['commands'][] = ['name' => $row['name'], 'signature' => $row['signature']];
        }

        foreach (ServiceProvider::publishableGroups() as $tag) {
            if (! str_starts_with($tag, 'chatom')) {
                continue;
            }

            foreach (ServiceProvider::publishableProviders() as $provider) {
                if (str_starts_with($provider, 'Chatom\\') && ServiceProvider::pathsToPublish($provider, $tag) !== []) {
                    $out[self::packageOfClass($provider)]['publishTags'][] = $tag;
                }
            }
        }

        /** @var Router $router */
        $router = $app->make('router');

        foreach ($router->getMiddleware() as $alias => $class) {
            if (str_starts_with($alias, 'chatom.')) {
                $out[self::packageOfClass($class)]['middleware'][] = $alias.' => '.$class;
            }
        }

        return self::sorted($out);
    }

    public static function packageOfFile(string $file): string
    {
        // packages/<package>/… now, packages/core/modules/<module>/… once a module moved into core.
        if (preg_match('~/packages/(?:core/modules/)?([^/]+)/(?:src|resources|config|routes)/~', str_replace('\\', '/', $file), $matches) !== 1) {
            throw new RuntimeException('Platform declaration has no package owner: '.$file);
        }

        return $matches[1];
    }

    private static function packageOfClass(string $class): string
    {
        return self::packageOfFile((string) (new ReflectionClass($class))->getFileName());
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $out
     */
    private static function flatten(string $prefix, array $node, array &$out): void
    {
        foreach ($node as $key => $value) {
            $path = $prefix.'.'.$key;

            if (is_array($value) && $value !== [] && ! array_is_list($value)) {
                self::flatten($path, $value, $out);

                continue;
            }

            $out[$path] = $value;
        }
    }

    /** @return list<array{name: string, method: string, uri: string, controller: string}> */
    private static function routes(Application $app): array
    {
        $prefix = trim(app(RouteSettings::class)->prefix, '/');
        $rows = [];

        /** @var Router $router */
        $router = $app->make('router');

        foreach ($router->getRoutes() as $route) {
            $name = $route->getName();

            if (! is_string($name) || ! str_starts_with($name, 'chatom.')) {
                continue;
            }

            $uri = $route->uri();

            if (! str_starts_with($uri, $prefix)) {
                continue;
            }

            $controller = $route->getControllerClass();

            if (! is_string($controller)) {
                throw new RuntimeException('Named Chatom route has no controller owner: '.$name);
            }

            $relative = ltrim(substr($uri, strlen($prefix)), '/');

            foreach ($route->methods() as $method) {
                if ($method !== 'HEAD') {
                    $rows[] = ['name' => $name, 'method' => $method, 'uri' => $relative, 'controller' => $controller];
                }
            }
        }

        return $rows;
    }

    /** @return list<array{name: string, signature: string, class: class-string}> */
    private static function commands(Application $app): array
    {
        $rows = [];

        foreach ($app->make(Kernel::class)->all() as $command) {
            $name = $command->getName();

            if (is_string($name) && str_starts_with($name, 'chatom')) {
                $rows[] = ['name' => $name, 'signature' => $command->getSynopsis(true), 'class' => $command::class];
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, array<string, mixed>>  $out
     * @return array<string, array<string, mixed>>
     */
    private static function sorted(array $out): array
    {
        foreach ($out as &$platform) {
            foreach (['providers', 'publishTags', 'middleware'] as $key) {
                if (isset($platform[$key])) {
                    $platform[$key] = array_values(array_unique($platform[$key]));
                    sort($platform[$key]);
                }
            }

            if (isset($platform['routes'])) {
                usort($platform['routes'], static fn (array $a, array $b): int => [$a['name'], $a['method'], $a['uri']] <=> [$b['name'], $b['method'], $b['uri']]);
            }

            if (isset($platform['commands'])) {
                usort($platform['commands'], static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
            }

            if (isset($platform['config'])) {
                ksort($platform['config']);
            }
        }
        unset($platform);
        ksort($out);

        return $out;
    }
}
