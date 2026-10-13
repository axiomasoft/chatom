<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\Drivers;

use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\Enums\DriverKind;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;

/** A second plugin that also claims the default push driver. */
final class RivalDriversPlugin implements Plugin
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest('test.rival-drivers');
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar->driver(DriverKind::Push, 'rival', RecordingPushFactory::class, default: true);
    }
}
