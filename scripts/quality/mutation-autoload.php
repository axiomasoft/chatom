<?php

declare(strict_types=1);

$original = getenv('CHATOM_MUTATION_ORIGINAL_PREPEND');

if (is_string($original) && $original !== '' && realpath($original) !== __FILE__) {
    require_once $original;
}
$root = dirname(__DIR__, 2);
$autoload = $root.'/vendor/autoload.php';
$testDirectory = getenv('CHATOM_MUTATION_TEST_DIRECTORY');

if (is_string($testDirectory) && $testDirectory !== '' && $testDirectory !== $root.'/tests') {
    $isSelfTest = realpath($testDirectory) === $testDirectory
        && is_dir($testDirectory)
        && str_starts_with($testDirectory, $root.'/var/mutation/self-test-')
        && in_array(basename($testDirectory), ['package-tests', 'root-tests'], true)
        && dirname(dirname($testDirectory)) === $root.'/var/mutation';

    if (! $isSelfTest) {
        $packageRoot = dirname($testDirectory);

        if (basename($testDirectory) !== 'tests'
            || dirname($packageRoot) !== $root.'/packages'
            || realpath($testDirectory) !== $testDirectory
            || ! is_file($packageRoot.'/composer.json')) {
            throw new RuntimeException('Invalid mutation test directory: '.$testDirectory);
        }
        // Composer file IDs are shared across vendors; classes and functions must use the same owner.
        $autoload = $packageRoot.'/vendor/autoload.php';

        if (! is_file($autoload)) {
            throw new RuntimeException('Missing owning package autoload: '.$autoload);
        }
    }
}
$loader = require $autoload;
foreach (glob($root.'/packages/*/composer.json') ?: [] as $manifest) {
    $config = json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
    foreach ($config['autoload-dev']['psr-4'] ?? [] as $namespace => $paths) {
        foreach ((array) $paths as $path) {
            $loader->addPsr4($namespace, dirname($manifest).'/'.$path);
        }
    }
}
