<?php

declare(strict_types=1);

namespace Chatom\Broadcasting\Internal\Drivers;

use Chatom\Storage\Contracts\DriverFactory;
use Illuminate\Contracts\Container\Container;

/** Builds the `redis` broadcasting driver. */
final class RedisDriverFactory implements DriverFactory
{
    public function make(Container $container, string $name): object
    {
        return $container->make(RedisBroadcastDriver::class);
    }
}
