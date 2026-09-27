<?php

declare(strict_types=1);

namespace Chatom\Plugins;

use Illuminate\Contracts\Foundation\Application;

/**
 * The only place a companion package may write into the core `chatom.*`
 * configuration or register a temporary core seam. Every method keeps the
 * "an explicit host setting wins" rule the providers used individually.
 *
 * @internal Temporary seam; replaced by the plugin registrar.
 */
final class LegacyRegistration
{
    /** Set a core driver default only while it is still the core fallback. */
    public static function defaultDriver(Application $app, string $type, string $name, string $coreFallback): void
    {
        if ($app['config']->get("chatom.drivers.{$type}") === $coreFallback) {
            $app['config']->set("chatom.drivers.{$type}", $name);
        }
    }

    /** @param array<string, mixed> $definition */
    public static function channelType(Application $app, string $key, array $definition): void
    {
        self::addKeyed($app, 'chatom.channel_types', $key, $definition);
    }

    /** @param array<string, mixed> $definition */
    public static function extension(Application $app, string $slug, array $definition): void
    {
        self::addKeyed($app, 'chatom.extensions', $slug, $definition);
    }

    /** @param class-string $provider */
    public static function panel(Application $app, string $provider): void
    {
        /** @var list<class-string> $panels */
        $panels = $app['config']->get('chatom.panels', []);

        if (! in_array($provider, $panels, true)) {
            $panels[] = $provider;
            $app['config']->set('chatom.panels', $panels);
        }
    }

    /** @param array<string, mixed> $definition */
    private static function addKeyed(Application $app, string $path, string $key, array $definition): void
    {
        /** @var array<string, array<string, mixed>> $items */
        $items = $app['config']->get($path, []);

        if (! array_key_exists($key, $items)) {
            $items[$key] = $definition;
            $app['config']->set($path, $items);
        }
    }
}
