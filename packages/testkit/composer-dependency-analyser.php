<?php

declare(strict_types=1);

use Chatom\Attachments\Data\AttachmentData;
use Chatom\Attachments\Enums\MediaState;
use Chatom\Poll\PollServiceProvider;
use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

$config = new Configuration;

// Optional fixtures run only in a consumer that installed the named companion.
// Keeping these optional preserves the core-only package installation.
$config->ignoreUnknownClasses([
    AttachmentData::class,
    MediaState::class,
    PollServiceProvider::class,
]);

// The Testbench distribution supplies the supported harness and CLI.
$config->ignoreErrorsOnPackage('orchestra/testbench', [ErrorType::UNUSED_DEPENDENCY]);

// Testbench owns the Laravel test application and replaces Illuminate components.
$config->ignoreErrorsOnPackage('laravel/framework', [ErrorType::SHADOW_DEPENDENCY]);

return $config;
