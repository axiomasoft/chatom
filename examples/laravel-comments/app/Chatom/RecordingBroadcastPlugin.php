<?php

declare(strict_types=1);

namespace App\Chatom;

use Chatom\Plugins\Contracts\DriverFactory;
use Packman\Extensions\Concerns\Composition\ContributesToSlots;
use Packman\Extensions\Contracts\Composition\WithSlots;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;

/** Registers the `recording` broadcast driver used by the comments example. */
final class RecordingBroadcastPlugin implements ExtensionPlugin, WithSlots
{
    use ContributesToSlots;

    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: 'example.recording-broadcast', requires: ['chatom.core']);
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    /** @return list<array{slot: class-string, id: string, implementation: class-string, priority?: int, key?: string|null}> */
    public function slotContributions(): array
    {
        return [
            [
                'slot' => DriverFactory::class,
                'id' => 'broadcast.recording',
                'implementation' => RecordingBroadcastDriverFactory::class,
                'key' => 'broadcast.recording',
            ],
        ];
    }
}
