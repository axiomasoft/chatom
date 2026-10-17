<?php

declare(strict_types=1);

use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Tests\Arch\Support\OwnersCatalogue;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../vendor/autoload.php';

$root = dirname(__DIR__);
$check = in_array('--check', $argv, true);
$catalogue = OwnersCatalogue::fromRoot($root);
$providers = $catalogue->providers();

$app = (require __DIR__.'/all-modules-application.php')($providers);
$app->make(Kernel::class)->bootstrap();
$graph = $app->make(RuntimeDefinitions::class)->plugins;
$owners = ['core' => $catalogue->directories('resources')['core'], ...array_filter($graph->resourceRoots, is_string(...))];
$stale = false;

foreach ($owners as $id => $resourceRoot) {
    $nodes = [];

    foreach ($graph->nodes as $slug => $node) {
        if ($graph->nodeOwners[$slug] === $id) {
            $nodes[] = ['slug' => $slug, 'version' => $node->version, 'kind' => $node->kind->value, 'storage' => $node->storage->value, 'interactive' => $node->isInteractive()];
        }
    }
    usort($nodes, static fn (array $left, array $right): int => strcmp($left['slug'], $right['slug']));
    $path = $resourceRoot.'/contracts/nodes.json';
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
