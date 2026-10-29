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
$suggested = array_keys((array) (json_decode((string) file_get_contents(__DIR__.'/composer.json'), true, flags: JSON_THROW_ON_ERROR)['suggest'] ?? []));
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

        // A suggested component (illuminate/redis) is optional: only the driver that needs it loads it.
        if (in_array($component, $suggested, true)) {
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

if (! isset($manifest->dependencies['laravel/framework'])) {
    $config->ignoreErrorsOnPackage('laravel/framework', [ErrorType::SHADOW_DEPENDENCY]);
}

// DefinitionsCache optionally invalidates bytecode after atomic replacement.
// The call is guarded by function_exists(); consumers without OPcache are supported.
if (($result->getUsages()['ext-zend-opcache'] ?? []) !== []) {
    $config->ignoreErrorsOnExtensionAndPath(
        'ext-zend-opcache',
        __DIR__.'/src/Configuration/Internal/Services/DefinitionsCache.php',
        [ErrorType::SHADOW_DEPENDENCY],
    );
}

// Durable CLI workers fail closed in DeliveryTimeout::assertAvailable() before using pcntl.
// The core install remains supported without this optional worker capability.
$config->ignoreErrorsOnExtensionAndPath('ext-pcntl', __DIR__.'/src/Outbox/Internal/DeliveryTimeout.php', [ErrorType::SHADOW_DEPENDENCY]);

// A dependency only a module needs is a `suggest` of the engine (ext-curl, ext-fileinfo, symfony/process, …): it may be
// used by a package that is installed only when the host requires it; the engine's own src/
// stays strict, so a suggested dependency used by core still fails as a shadow.
foreach ($suggested as $name) {
    $inModules = array_filter(
        array_merge(...array_values($result->getUsages()[$name] ?? [])),
        static fn ($usage): bool => str_starts_with($usage->getFilepath(), __DIR__.'/modules/'),
    );

    if ($inModules === []) {
        continue;
    }

    // A suggested package the test harness installs (symfony/process) is a dev requirement: report it as one.
    $type = ($manifest->dependencies[$name] ?? null) === true ? ErrorType::DEV_DEPENDENCY_IN_PROD : ErrorType::SHADOW_DEPENDENCY;
    str_starts_with($name, 'ext-')
        ? $config->ignoreErrorsOnExtensionAndPath($name, __DIR__.'/modules', [$type])
        : $config->ignoreErrorsOnPackageAndPath($name, __DIR__.'/modules', [$type]);
}

return $config;
