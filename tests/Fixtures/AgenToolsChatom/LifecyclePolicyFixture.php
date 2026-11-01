<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\AgenToolsChatom;

use Chatom\Messages\Contracts\MessagePurgeMemberV2;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\Data\PurgeMemberDefinition;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Spaces\Data\SpaceId;

/** Component hold/veto fixture, NOT a production retention policy. */
final class LifecyclePolicyFixture implements MessagePurgeMemberV2, Plugin
{
    public static bool $hold = false;

    public static int $cleanupCalls = 0;

    public function manifest(): PluginManifest
    {
        return new PluginManifest('fixture.lifecycle-policy');
    }

    public function register(PluginRegistrar $registrar): void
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
