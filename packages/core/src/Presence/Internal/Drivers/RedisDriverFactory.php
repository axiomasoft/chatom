<?php

declare(strict_types=1);

namespace Chatom\Presence\Internal\Drivers;

use Chatom\Plugins\Contracts\DriverFactory;
use Chatom\Plugins\Enums\DriverKind;
use Illuminate\Contracts\Container\Container;

/** Builds the `redis` presence driver. */
final class RedisDriverFactory implements DriverFactory
{
    public function make(Container $container, DriverKind $kind, string $name): object
    {
        return $container->make(RedisPresenceStore::class);
    }
}
