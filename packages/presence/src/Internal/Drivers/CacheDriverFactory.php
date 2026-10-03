<?php

declare(strict_types=1);

namespace Chatom\Presence\Internal\Drivers;

use Chatom\Storage\Contracts\DriverFactory;
use Illuminate\Contracts\Container\Container;

/** Builds the `cache` presence driver. */
final class CacheDriverFactory implements DriverFactory
{
    public function make(Container $container, string $name): object
    {
        return $container->make(CachePresenceStore::class);
    }
}
