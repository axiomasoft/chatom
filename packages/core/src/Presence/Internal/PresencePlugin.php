<?php

declare(strict_types=1);

namespace Chatom\Presence\Internal;

use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\Enums\DriverKind;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Presence\Internal\Drivers\CacheDriverFactory;
use Chatom\Presence\Internal\Drivers\RedisDriverFactory;

/** The presence drivers; core registers it always. Its HTTP endpoints load only through `chatom.route.endpoints`. */
final class PresencePlugin implements Plugin
{
    public const string ID = 'chatom.presence';

    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: self::ID);
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar
            ->driver(DriverKind::Presence, 'cache', CacheDriverFactory::class, default: true)
            ->driver(DriverKind::Presence, 'redis', RedisDriverFactory::class);
    }
}
