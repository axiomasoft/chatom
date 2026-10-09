<?php

declare(strict_types=1);

namespace App\Chatom;

use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;

/** Registers the `recording` broadcast driver used by the comments example. */
final class RecordingBroadcastPlugin implements Plugin
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: 'example.recording-broadcast', package: 'example/laravel-comments');
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar->driver('broadcast', 'recording', RecordingBroadcastDriverFactory::class);
    }
}
