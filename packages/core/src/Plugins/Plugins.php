<?php

declare(strict_types=1);

namespace Chatom\Plugins;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\Exceptions\InvalidPluginException;
use Illuminate\Contracts\Foundation\Application;
use LogicException;

/**
 * Registration entry for plugin service providers: `Plugins::add($this->app, AcmeBadgePlugin::class)` from
 * ServiceProvider::register(). Only class names are stored; the graph compiler instantiates them.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class Plugins
{
    private const string KEY = 'chatom.plugins';

    private const string OFFERED_KEY = 'chatom.modules.offered';

    /**
     * Idempotent per class; refused once the definitions are resolved.
     *
     * @param  string  ...$plugins  classes implementing Plugin
     *
     * @throws InvalidPluginException
     */
    public static function add(Application $app, string ...$plugins): void
    {
        $known = self::registered($app);

        foreach ($plugins as $plugin) {
            if (! is_a($plugin, Plugin::class, true)) {
                throw InvalidPluginException::notAPlugin($plugin);
            }

            if (in_array($plugin, $known, true)) {
                continue;
            }

            if ($app->resolved(RuntimeDefinitions::class)) {
                throw new LogicException('Plugins must register before definitions are resolved.');
            }
            $known[] = $plugin;
        }
        $app->instance(self::KEY, $known);
    }

    /**
     * Distribution module: offers `$plugin` and registers it only when its manifest id is listed in `chatom.modules`.
     * Returns whether the provider may register anything else. The provider calls it first in `register()`; when it
     * returns false the provider registers and boots nothing at all. Never resolves a service and never reads a file:
     * the list is read from the config repository, which exists before any provider registers.
     *
     * @param  string  $plugin  class implementing Plugin
     *
     * @throws InvalidPluginException
     */
    public static function module(Application $app, string $plugin): bool
    {
        if (! is_a($plugin, Plugin::class, true)) {
            throw InvalidPluginException::notAPlugin($plugin);
        }
        $id = (new $plugin)->manifest()->id;
        $offered = self::offered($app);

        if (! in_array($id, $offered, true)) {
            $app->instance(self::OFFERED_KEY, [...$offered, $id]);
        }

        if (! in_array($id, self::activeModules($app), true)) {
            return false;
        }
        self::add($app, $plugin);

        return true;
    }

    /**
     * The module ids `chatom.modules` asks for; a malformed value is reported by ModulesSection at compile.
     *
     * @return list<string>
     */
    public static function activeModules(Application $app): array
    {
        $modules = $app->bound('config') ? $app->make('config')->get('chatom.modules', []) : [];

        return is_array($modules) ? array_values(array_filter($modules, is_string(...))) : [];
    }

    /**
     * Module ids the installed module providers offered so far.
     *
     * @return list<string>
     */
    public static function offered(Application $app): array
    {
        $offered = $app->bound(self::OFFERED_KEY) ? $app->make(self::OFFERED_KEY) : [];

        return is_array($offered) ? array_values(array_filter($offered, is_string(...))) : [];
    }

    /**
     * Registration order, which is not significant: the compiler sorts the graph.
     *
     * @return list<class-string<Plugin>>
     */
    public static function registered(Application $app): array
    {
        $registered = $app->bound(self::KEY) ? $app->make(self::KEY) : [];

        if (! is_array($registered)) {
            throw new LogicException('Invalid registered plugins.');
        }
        $plugins = [];
        foreach ($registered as $plugin) {
            if (! is_string($plugin) || ! is_a($plugin, Plugin::class, true)) {
                throw new LogicException('Invalid registered plugin class.');
            }
            $plugins[] = $plugin;
        }

        return $plugins;
    }
}
