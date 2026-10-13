<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use ShipMonk\ComposerDependencyAnalyser\Analyser;
use ShipMonk\ComposerDependencyAnalyser\ComposerJson;
use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;
use ShipMonk\ComposerDependencyAnalyser\Stopwatch;

$config = new Configuration;
$manifest = new ComposerJson(__DIR__.'/composer.json');
$scan = new Configuration;
foreach ($manifest->autoloadPaths as $path => $isDev) {
    $scan->addPathToScan($path, $isDev);
}

// Testbench installs laravel/framework, which replaces the Illuminate components.
// Resolve the analyser's actual usages to their component before ignoring that
// physical vendor owner. Missing production components still fail as shadows.
$result = (new Analyser(new Stopwatch, $manifest->composerVendorDir, ClassLoader::getRegisteredLoaders(), $scan, $manifest->dependencies))->run();
$usedComponents = [];
$missingComponents = [];
foreach ($result->getUsages()['laravel/framework'] ?? [] as $symbol => $usages) {
    if (! str_starts_with($symbol, 'Illuminate\\')) {
        continue; // Laravel host helpers are supplied by the Testbench application.
    }

    $filename = (new ReflectionClass($symbol))->getFileName();

    if ($filename === false || preg_match('~/src/Illuminate/([^/]+)/~', $filename, $matches) !== 1) {
        throw new RuntimeException('Cannot resolve Illuminate component: '.$symbol);
    }

    $component = $matches[1] === 'Foundation' ? 'laravel/framework' : 'illuminate/'.strtolower($matches[1]);
    foreach ($usages as $usage) {
        if (! str_starts_with($usage->getFilepath(), __DIR__.'/src/')) {
            continue;
        }

        if (($manifest->dependencies[$component] ?? null) !== false) {
            $missingComponents[$component] = $symbol;

            continue;
        }

        if ($component !== 'laravel/framework') {
            $usedComponents[$component] = true;
        }
    }
}

if ($missingComponents !== []) {
    throw new RuntimeException('Shadow dependencies: '.json_encode($missingComponents, JSON_THROW_ON_ERROR));
}

foreach (array_keys($usedComponents) as $component) {
    // The real usage was checked above; framework replacement hides its owner.
    $config->ignoreErrorsOnPackage($component, [ErrorType::UNUSED_DEPENDENCY]);
}

// The forum no longer names the attachments plugin (a plugin names no sibling); the Composer edge stays until the
// package consolidation, so that installing the forum still installs the provider of message files its tests use.
$config->ignoreErrorsOnPackage('axiomasoft/chatom-attachments', [ErrorType::PROD_DEPENDENCY_ONLY_IN_DEV]);

if (! isset($manifest->dependencies['laravel/framework'])) {
    $config->ignoreErrorsOnPackage('laravel/framework', [ErrorType::SHADOW_DEPENDENCY]);
}

return $config;
