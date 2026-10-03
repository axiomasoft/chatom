<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Drivers;

use Chatom\Storage\Contracts\DriverFactory;
use Illuminate\Contracts\Container\Container;

/** Builds the `flysystem` storage driver. */
final class FlysystemDriverFactory implements DriverFactory
{
    public function make(Container $container, string $name): object
    {
        return $container->make(FlysystemStorageDriver::class);
    }
}
