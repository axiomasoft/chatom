<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Drivers;

use Chatom\Plugins\Contracts\DriverFactory;
use Chatom\Plugins\Enums\DriverKind;
use Illuminate\Contracts\Container\Container;

/** Builds the `flysystem` storage driver. */
final class FlysystemDriverFactory implements DriverFactory
{
    public function make(Container $container, DriverKind $kind, string $name): object
    {
        return $container->make(FlysystemStorageDriver::class);
    }
}
