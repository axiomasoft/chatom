<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\Drivers;

use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\Enums\DriverKind;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;

/** Declares the same (kind, name) as DriversPlugin. */
final class DuplicateDriverPlugin implements Plugin
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest('test.duplicate-driver');
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar->driver(DriverKind::Push, 'recording', RecordingPushFactory::class);
    }
}
