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
