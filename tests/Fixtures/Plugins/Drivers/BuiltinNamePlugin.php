<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\Drivers;

use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\Enums\DriverKind;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;

/** Claims the name of the core built-in push driver, which the graph refuses. */
final class BuiltinNamePlugin implements Plugin
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest('test.builtin-name');
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar->driver(DriverKind::Push, 'null', RecordingPushFactory::class);
    }
}
