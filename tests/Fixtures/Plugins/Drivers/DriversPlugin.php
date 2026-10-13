<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\Drivers;

use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\Enums\DriverKind;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;

/** Registers a default push driver and a second named push driver. */
final class DriversPlugin implements Plugin
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest('test.drivers');
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar
            ->driver(DriverKind::Push, 'recording', RecordingPushFactory::class, default: true)
            ->driver(DriverKind::Push, 'echo-push', RecordingPushFactory::class);
    }
}
