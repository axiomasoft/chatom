<?php

declare(strict_types=1);
use Illuminate\Contracts\Console\Kernel;

// Called by the packed-consumer pipeline, inside that consumer's own PHP/runtime and no-dev autoloader.
$started = hrtime(true);
$directory = realpath($argv[1] ?? '') ?: throw new RuntimeException('Missing installed consumer');
require $directory.'/vendor/autoload.php';
require_once __DIR__.'/measure-package-budgets.php';
$app = require $directory.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$bootMilliseconds = (hrtime(true) - $started) / 1e6;
$bootMemory = memory_get_peak_usage(true);
$paths = $roots = [];
foreach (glob($directory.'/vendor/axiomasoft/*/composer.json') ?: [] as $path) {
    $manifest = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    $slug = $manifest['name'] === 'axiomasoft/chatom' ? 'core' : substr($manifest['name'], strlen('axiomasoft/chatom-'));
    $paths[$slug] = dirname($path);
    $roots[dirname($path)] = '@'.$slug;
}
$deterministic = packageBudgetRuntimeMetrics($app, $roots, $paths);
echo json_encode(['deterministic' => $deterministic, 'boot_ms' => $bootMilliseconds, 'memory_bytes' => $bootMemory,
    'php' => PHP_VERSION, 'host' => hash('sha256', php_uname()), 'dependency_lock_sha256' => hash_file('sha256', $directory.'/composer.lock'), 'cache' => 'uncached', 'packages' => array_keys($paths), 'verdict' => 'OBSERVED'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
