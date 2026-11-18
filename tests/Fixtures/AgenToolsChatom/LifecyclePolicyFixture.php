<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\AgenToolsChatom;

use Chatom\Messages\Contracts\MessagePurgeMemberV2;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\Data\PurgeMemberDefinition;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Spaces\Data\SpaceId;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;

/** Component hold/veto fixture, NOT a production retention policy. */
final class LifecyclePolicyFixture implements ChatomExtension, ExtensionPlugin, MessagePurgeMemberV2
{
    public static bool $hold = false;

    public static int $cleanupCalls = 0;

    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest('fixture.lifecycle-policy');
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        $registrar->purgeMemberDefinition(new PurgeMemberDefinition('fixture.lifecycle-policy.hold', self::class));
    }

    public function blocksPurge(SpaceId $space, MessageId $message): bool
    {
        return self::$hold;
    }

    public function purge(SpaceId $space, MessageSnapshot $message): void
    {
        self::$cleanupCalls++;
    }
}
