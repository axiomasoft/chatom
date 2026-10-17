<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

$config = new Configuration;

// Pest is the runner the contract suites are written for; consumers of the testkit provide it.
$config->ignoreErrorsOnPackage('pestphp/pest', [ErrorType::UNUSED_DEPENDENCY]);

// The Testbench distribution supplies the supported harness and CLI.
$config->ignoreErrorsOnPackage('orchestra/testbench', [ErrorType::UNUSED_DEPENDENCY]);

// Testbench owns the Laravel test application and replaces Illuminate components.
$config->ignoreErrorsOnPackage('laravel/framework', [ErrorType::SHADOW_DEPENDENCY]);

return $config;
