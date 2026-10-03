<?php

declare(strict_types=1);

namespace Chatom\Testkit;

use Chatom\ChatManager;
use Chatom\Testkit\Internal\Plugins\FixtureDriverFactory;
use Chatom\Testkit\Internal\Plugins\FixturePlugins;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;

/** Install a test driver factory through the plugin graph; runtime resolution still checks its contract. */
final class DriverTesting
{
    /** @param  Closure(Container): object  $factory */
    public static function register(Application $app, string $type, string $name, Closure $factory): void
    {
        $factoryClass = FixtureDriverFactory::forType($type);
        FixturePlugins::add($app, __NAMESPACE__, [['driver', [$type, $name, $factoryClass]]], 'driver');
        $app->instance($factoryClass.':'.$name, $factory);
        $app->forgetInstance(ChatManager::class);
    }
}
