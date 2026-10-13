<?php

declare(strict_types=1);

namespace Chatom\Presence;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\Enums\DriverKind;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Presence\Internal\Drivers\CacheDriverFactory;
use Chatom\Presence\Internal\Drivers\RedisDriverFactory;

/** The presence drivers and HTTP routes. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class PresencePlugin implements Plugin
{
    public const string ID = 'chatom.presence';

    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: self::ID, resourceRoot: dirname(__DIR__).'/resources');
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar
            ->driver(DriverKind::Presence, 'cache', CacheDriverFactory::class, default: true)
            ->driver(DriverKind::Presence, 'redis', RedisDriverFactory::class)
            ->routes(__DIR__.'/../routes/api.php');
    }
}
