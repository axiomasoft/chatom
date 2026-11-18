<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\Drivers;

use Chatom\Plugins\Contracts\DriverFactory;
use Packman\Extensions\Concerns\Composition\ContributesToSlots;
use Packman\Extensions\Contracts\Composition\WithSlots;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;

/** Claims the name of the core built-in push driver, which the graph refuses. */
final class BuiltinNamePlugin implements ExtensionPlugin, WithSlots
{
    use ContributesToSlots;

    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest('test.builtin-name');
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    /** @return list<array{slot: class-string, id: string, implementation: class-string, priority?: int, key?: string|null}> */
    public function slotContributions(): array
    {
        return [
            ['slot' => DriverFactory::class, 'id' => 'push.null', 'implementation' => RecordingPushFactory::class, 'key' => 'push.null'],
        ];
    }
}
