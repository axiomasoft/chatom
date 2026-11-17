<?php

declare(strict_types=1);

namespace Chatom\Presence\Internal\Drivers;

use Chatom\Plugins\Contracts\DriverFactory;
use Chatom\Plugins\Enums\DriverKind;
use Illuminate\Contracts\Container\Container;
use Packman\Attributes\Internal;

/** Builds the `cache` presence driver. */
#[Internal]
final class CacheDriverFactory implements DriverFactory
{
    public function make(Container $container, DriverKind $kind, string $name): object
    {
        return $container->make(CachePresenceStore::class);
    }
}
