<?php

declare(strict_types=1);

namespace Chatom\Broadcasting\Internal\Drivers;

use Chatom\Plugins\Contracts\DriverFactory;
use Chatom\Plugins\Enums\DriverKind;
use Illuminate\Contracts\Container\Container;
use Packman\Attributes\Internal;

/** Builds the `echo` broadcasting driver. */
#[Internal]
final class EchoDriverFactory implements DriverFactory
{
    public function make(Container $container, DriverKind $kind, string $name): object
    {
        return $container->make(LaravelEchoBroadcastDriver::class);
    }
}
