<?php

declare(strict_types=1);

namespace Chatom\Search\Internal\Drivers;

use Chatom\Plugins\Contracts\DriverFactory;
use Chatom\Plugins\Enums\DriverKind;
use Illuminate\Contracts\Container\Container;

/** Builds the `database` search driver. */
final class DatabaseDriverFactory implements DriverFactory
{
    public function make(Container $container, DriverKind $kind, string $name): object
    {
        return $container->make(DatabaseSearchDriver::class);
    }
}
