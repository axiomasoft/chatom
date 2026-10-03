<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Plugins;

use Chatom\Storage\Contracts\DriverFactory;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

/** @internal Container-bound test factories stay separate for each driver type and name. */
abstract class FixtureDriverFactory implements DriverFactory
{
    /** @return class-string<self> */
    public static function forType(string $type): string
    {
        return match ($type) {
            'broadcast' => BroadcastFixtureFactory::class,
            'storage' => StorageFixtureFactory::class,
            'push' => PushFixtureFactory::class,
            'search' => SearchFixtureFactory::class,
            'presence' => PresenceFixtureFactory::class,
            default => throw new InvalidArgumentException("Unknown chatom driver type [{$type}]."),
        };
    }

    public function make(Container $container, string $name): object
    {
        return ($container->make(static::class.':'.$name))($container);
    }
}
