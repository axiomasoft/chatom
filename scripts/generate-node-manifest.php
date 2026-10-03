<?php

declare(strict_types=1);

use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Illuminate\Contracts\Console\Kernel;
use Orchestra\Testbench\Foundation\Application;

require __DIR__.'/../vendor/autoload.php';

$root = dirname(__DIR__);
$check = in_array('--check', $argv, true);
$providers = [];
$directories = [];

foreach (glob($root.'/packages/*/composer.json') ?: [] as $path) {
    $manifest = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    $directories[$manifest['name']] = dirname($path);
    // The full metapackage duplicates providers; registration is deduplicated below.
    $providers = [...$providers, ...($manifest['extra']['laravel']['providers'] ?? [])];
}
$providers = array_values(array_unique($providers));
sort($providers);

$app = Application::create(options: ['extra' => [
    'providers' => $providers,
    'env' => ['APP_ENV=testing', 'DB_CONNECTION=sqlite', 'DB_DATABASE=:memory:'],
    'dont-discover' => ['*'],
]]);
$app->make(Kernel::class)->bootstrap();
$graph = $app->make(RuntimeDefinitions::class)->plugins;
$owners = ['core' => 'axiomasoft/chatom', ...$graph->packages];
$stale = false;

foreach ($owners as $id => $package) {
    $nodes = [];

    foreach ($graph->nodes as $slug => $node) {
        if ($graph->nodeOwners[$slug] === $id) {
            $nodes[] = ['slug' => $slug, 'version' => $node->version, 'kind' => $node->kind->value, 'storage' => $node->storage->value, 'interactive' => $node->isInteractive()];
        }
    }
    usort($nodes, static fn (array $left, array $right): int => strcmp($left['slug'], $right['slug']));
    $path = $directories[$package].'/resources/contracts/nodes.json';
    $content = json_encode(['schema' => 'chatom-nodes/v1', 'plugin' => $id, 'nodes' => $nodes], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";

    if (is_file($path) && file_get_contents($path) === $content) {
        continue;
    }

    if ($check) {
        fwrite(STDERR, 'node-manifest: stale '.substr($path, strlen($root) + 1)."\n");
        $stale = true;
    } else {
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }
        file_put_contents($path, $content);
    }
}
exit($stale ? 1 : 0);
