<?php

declare(strict_types=1);

use Chatom\Tests\Arch\Support\ApiSurface;

require_once __DIR__.'/vendor/autoload.php';

$root = __DIR__;
$surface = ApiSurface::fromRoot($root);
$paths = [];

foreach ($surface->types() as $type => $owner) {
    if ($surface->classify($type)['layer'] !== 'none') {
        $paths[] = $owner['file'];
    }
}

$contracts = $root.'/packages/testkit/src/Contracts';

if (is_dir($contracts)) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($contracts, FilesystemIterator::SKIP_DOTS)) as $entry) {
        if ($entry->isFile() && $entry->getExtension() === 'php') {
            $paths[] = $entry->getPathname();
        }
    }
}

$paths = array_values(array_unique($paths));
sort($paths);

if ($paths === []) {
    throw new RuntimeException('Public PHPStan profile found no marked product files or testkit contracts.');
}

return [
    'includes' => [
        'phpstan.rules.neon',
        'phpstan.host.neon.php',
        'vendor/tomasvotruba/type-coverage/config/extension.neon',
    ],
    'parameters' => [
        'paths' => $paths,
        'type_coverage' => [
            'constant_type' => 0,
            'param_type' => 100,
            'property_type' => 100,
            'return_type' => 100,
        ],
    ],
];
