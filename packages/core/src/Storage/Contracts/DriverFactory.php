<?php

declare(strict_types=1);

namespace Chatom\Storage\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Messages\Contracts\SearchDriver;
use Chatom\Notifications\Contracts\PushDriver;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Chatom\Realtime\Contracts\PresenceStore;
use Illuminate\Contracts\Container\Container;

/**
 * Builds a plugin driver by name (registered with PluginRegistrar::driver()); replaces ChatManager::extend() closures
 * so the plugin graph stays cacheable.
 */
#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
interface DriverFactory
{
    /** @return StorageDriver|PushDriver|SearchDriver|PresenceStore|BroadcastDriver */
    public function make(Container $container, string $name): object;
}
