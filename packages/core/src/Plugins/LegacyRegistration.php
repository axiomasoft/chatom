<?php

declare(strict_types=1);

namespace Chatom\Plugins;

use Chatom\Outbox\Contracts\OutboxConsumer;
use Chatom\Plugins\Legacy\DoctorSliceContributor;
use Chatom\Plugins\Legacy\MessagePurgeParticipant;
use Chatom\Plugins\Legacy\PanelSchemaContributor;
use Chatom\Plugins\Legacy\Pruner;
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
    /** @param class-string<OutboxConsumer> $contributor */
    public static function outboxConsumer(Application $app, string $contributor): void
    {
        $app->tag([$contributor], 'chatom.legacy.outbox-consumers');
    }

    /** @return iterable<OutboxConsumer> */
    public static function outboxConsumers(Application $app): iterable
    {
        return $app->tagged('chatom.legacy.outbox-consumers');
    }

    /** @param class-string<MessagePurgeParticipant> $contributor */
    public static function purgeParticipant(Application $app, string $contributor): void
    {
        $app->tag([$contributor], 'chatom.legacy.purge');
    }

    /** @return iterable<MessagePurgeParticipant> */
    public static function purgeParticipants(Application $app): iterable
    {
        return $app->tagged('chatom.legacy.purge');
    }

    /** @param class-string<Pruner> $contributor */
    public static function pruner(Application $app, string $contributor): void
    {
        $app->tag([$contributor], 'chatom.legacy.pruners');
    }

    /** @return iterable<Pruner> */
    public static function pruners(Application $app): iterable
    {
        return $app->tagged('chatom.legacy.pruners');
    }

    /** @param class-string<DoctorSliceContributor> $contributor */
    public static function doctorSlice(Application $app, string $contributor): void
    {
        $app->tag([$contributor], 'chatom.legacy.doctor-slices');
    }

    /** @return iterable<DoctorSliceContributor> */
    public static function doctorSlices(Application $app): iterable
    {
        return $app->tagged('chatom.legacy.doctor-slices');
    }

    /** @param class-string<PanelSchemaContributor> $contributor */
    public static function panelSchema(Application $app, string $contributor): void
    {
        $app->tag([$contributor], 'chatom.legacy.panel-schema');
    }

    /** @return iterable<PanelSchemaContributor> */
    public static function panelSchemas(Application $app): iterable
    {
        return $app->tagged('chatom.legacy.panel-schema');
    }

    /** @param array<string, string> $values */
    public static function panelTables(Application $app, array $values): void
    {
        foreach ($values as $key => $value) {
            if ($app['config']->get("chatom.table_names.{$key}") === null) {
                $app['config']->set("chatom.table_names.{$key}", $value);
            }
        }
    }

    /** @param array<string, string> $values */
    public static function panelModels(Application $app, array $values): void
    {
        foreach ($values as $key => $value) {
            if ($app['config']->get("chatom.models.{$key}") === null) {
                $app['config']->set("chatom.models.{$key}", $value);
            }
        }
    }

    /** @param list<string>|null $values
     * @return list<string>
     */
    public static function telemetryLabelValues(Application $app, string $key, ?array $values = null): array
    {
        $map = $app->bound('chatom.legacy.telemetry') ? $app->make('chatom.legacy.telemetry') : [];

        if ($values !== null) {
            $map[$key] = array_values(array_unique([...($map[$key] ?? []), ...$values]));
            $app->instance('chatom.legacy.telemetry', $map);
        }

        return $map[$key] ?? [];
    }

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
