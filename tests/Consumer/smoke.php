<?php

declare(strict_types=1);

/**
 * Artifact-consumer smoke: discovery, container boot, config, migrations, one route listing.
 * Executed inside a disposable Laravel application (not the monorepo testbench).
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Route;

$root = __DIR__;

$autoload = $root.'/vendor/autoload.php';
$bootstrap = $root.'/bootstrap/app.php';

if (! is_file($autoload) || ! is_file($bootstrap)) {
    fwrite(STDERR, "smoke: missing vendor/autoload.php or bootstrap/app.php\n");
    exit(1);
}

require $autoload;
$app = require $bootstrap;
/** @var Kernel $kernel */
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

$requiredProviders = array_values(array_filter(
    explode(',', getenv('CHATOM_SMOKE_PROVIDERS') ?: 'Chatom\\ChatomServiceProvider'),
    static fn (string $class): bool => $class !== '',
));

$loaded = $app->getLoadedProviders();
foreach ($requiredProviders as $provider) {
    if (! isset($loaded[$provider])) {
        fwrite(STDERR, "smoke: provider not loaded: {$provider}\n");
        exit(1);
    }
}

if ($app->make('config')->get('chatom') === null) {
    fwrite(STDERR, "smoke: chatom config is missing\n");
    exit(1);
}

$kernel->call('migrate', ['--force' => true, '--no-interaction' => true]);

$routes = Route::getRoutes();
$prefix = (string) $app->make('config')->get('chatom.route.prefix', 'api/chatom');
$matched = 0;
foreach ($routes as $route) {
    if (str_starts_with($route->uri(), $prefix)) {
        $matched++;
    }
}

if ($matched < 1) {
    fwrite(STDERR, "smoke: expected at least one route under prefix {$prefix}\n");
    exit(1);
}

fwrite(STDOUT, 'smoke: ok providers='.count($requiredProviders)." routes={$matched}\n");
exit(0);
