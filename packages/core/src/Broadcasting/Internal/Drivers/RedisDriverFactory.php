<?php

declare(strict_types=1);

namespace Chatom\Broadcasting\Internal\Drivers;

use Chatom\Plugins\Contracts\DriverFactory;
use Chatom\Plugins\Enums\DriverKind;
use Illuminate\Contracts\Container\Container;
use Packman\Attributes\Internal;

/** Builds the `redis` broadcasting driver. */
#[Internal]
final class RedisDriverFactory implements DriverFactory
{
    public function make(Container $container, DriverKind $kind, string $name): object
    {
        return $container->make(RedisBroadcastDriver::class);
    }
}
