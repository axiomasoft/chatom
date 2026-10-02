<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\Drivers;

use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;

/** Registers a default push driver and a second named push driver. */
final class DriversPlugin implements Plugin
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest('test.drivers', 'chatom/test-drivers');
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar
            ->driver('push', 'recording', RecordingPushFactory::class, default: true)
            ->driver('push', 'echo-push', RecordingPushFactory::class);
    }
}
