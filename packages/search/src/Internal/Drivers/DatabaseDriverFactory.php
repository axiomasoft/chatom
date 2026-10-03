<?php

declare(strict_types=1);

namespace Chatom\Search\Internal\Drivers;

use Chatom\Storage\Contracts\DriverFactory;
use Illuminate\Contracts\Container\Container;

/** Builds the `database` search driver. */
final class DatabaseDriverFactory implements DriverFactory
{
    public function make(Container $container, string $name): object
    {
        return $container->make(DatabaseSearchDriver::class);
    }
}
