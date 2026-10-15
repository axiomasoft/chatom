<?php

declare(strict_types=1);

/**
 * Probe of a HostApplication: boots the host's console kernel (the framework bootstrappers: cached config, providers,
 * cached routes) and writes what it registered as JSON. Run in its own process — `php probe.php <base> <repository> <out>`.
 * Routes and commands come from the host's own `route:list --json` and `list --format=json`; the rest is read from
 * the booted container. Only Chatom entries are kept, sorted, so two hosts compare as sets.
 */

use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Plugins\Plugins;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;

[, $base, $repository, $out] = $argv + [null, null, null, null];

if (! is_string($base) || ! is_string($repository) || ! is_string($out)) {
    fwrite(STDERR, "usage: probe.php <base> <repository> <out>\n");
    exit(2);
}

require $base.'/vendor/autoload.php';

/** @var Application $app */
$app = require $base.'/bootstrap/app.php';
$kernel = $app->make(Kernel::class);

try {
    $kernel->bootstrap();
} catch (Throwable $e) {
    // The framework handler would render the error and still exit 0.
    fwrite(STDERR, $e::class.': '.$e->getMessage().PHP_EOL);
    exit(1);
}

$chatom = static fn (string $value): bool => str_contains($value, 'Chatom\\') || str_starts_with($value, 'chatom');
$sorted = static function (array $values): array {
    $values = array_values(array_unique($values));
    sort($values, SORT_STRING);

    return $values;
};
$describe = static function (mixed $listener): string {
    if (is_string($listener)) {
        return $listener;
    }

    if (is_array($listener) && count($listener) === 2) {
        return (is_object($listener[0]) ? $listener[0]::class : (string) $listener[0]).'@'.(string) $listener[1];
    }

    if ($listener instanceof Closure) {
        $scope = (new ReflectionFunction($listener))->getClosureScopeClass();

        return 'closure@'.($scope?->getName() ?? '-');
    }

    return is_object($listener) ? $listener::class : get_debug_type($listener);
};
$relative = static function (string $path) use ($repository): string {
    $real = realpath($path);
    $path = str_replace('\\', '/', $real === false ? $path : $real);
    $root = str_replace('\\', '/', (string) realpath($repository)).'/';

    return str_starts_with($path, $root) ? substr($path, strlen($root)) : $path;
};

$kernel->call('route:list', ['--json' => true]);
$routes = json_decode($kernel->output(), true, flags: JSON_THROW_ON_ERROR);
$kernel->call('list', ['--format' => 'json']);
$commands = json_decode($kernel->output(), true, flags: JSON_THROW_ON_ERROR);

$listeners = [];
foreach ($app['events']->getRawListeners() as $event => $registered) {
    foreach ((array) $registered as $listener) {
        $entry = $event.' => '.$describe($listener);

        if ($chatom($entry)) {
            $listeners[] = $entry;
        }
    }
}

$definitions = $app->bootstrapPath('cache/chatom.php');
$cache = is_file($definitions) ? require $definitions : null;

$probe = [
    'config_cached' => $app->configurationIsCached(),
    'routes_cached' => $app->routesAreCached(),
    'routes' => $sorted(array_map(
        static fn (array $route): string => implode(' ', [(string) ($route['name'] ?? '-'), (string) $route['method'], (string) $route['uri'], (string) $route['action']]),
        array_filter(is_array($routes) ? $routes : [], static fn (mixed $route): bool => is_array($route) && ($chatom((string) ($route['name'] ?? '')) || $chatom((string) ($route['action'] ?? '')))),
    )),
    'commands' => $sorted(array_filter(
        array_map(static fn (array $command): string => (string) $command['name'], is_array($commands) ? ($commands['commands'] ?? []) : []),
        static fn (string $name): bool => str_starts_with($name, 'chatom:'),
    )),
    'config' => $sorted(array_filter(array_keys($app['config']->all()), static fn (string $key): bool => str_starts_with($key, 'chatom'))),
    'bindings' => $sorted(array_filter(array_keys($app->getBindings()), $chatom)),
    'listeners' => $sorted($listeners),
    'migrations' => $sorted(array_map($relative, $app->make('migrator')->paths())),
    'registered' => $sorted(Plugins::registered($app)),
    'offered' => $sorted(Plugins::offered($app)),
    'graph' => $sorted($app->make(PluginContributions::class)->graph()->order),
    'definitions' => is_array($cache) && is_string($cache['fingerprint'] ?? null) ? $cache['fingerprint'] : null,
];

file_put_contents($out, json_encode($probe, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
