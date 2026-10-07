<?php

declare(strict_types=1);

$original = getenv('CHATOM_MUTATION_ORIGINAL_PREPEND');

if (is_string($original) && $original !== '' && realpath($original) !== __FILE__) {
    require_once $original;
}
$root = dirname(__DIR__, 2);
$loader = require $root.'/vendor/autoload.php';
foreach (glob($root.'/packages/*/composer.json') ?: [] as $manifest) {
    $config = json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
    foreach ($config['autoload-dev']['psr-4'] ?? [] as $namespace => $paths) {
        foreach ((array) $paths as $path) {
            $loader->addPsr4($namespace, dirname($manifest).'/'.$path);
        }
    }
}
