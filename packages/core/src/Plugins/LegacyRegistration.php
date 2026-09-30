<?php

declare(strict_types=1);

namespace Chatom\Plugins;

use Chatom\Attributes\Spi;
use Chatom\Capabilities\Enums\Capability;
use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Internal\Services\SectionRegistrar;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Outbox\Contracts\OutboxConsumer;
use Chatom\Plugins\Legacy\CapabilityEvaluator;
use Chatom\Plugins\Legacy\DoctorSliceContributor;
use Chatom\Plugins\Legacy\MessageContribution;
use Chatom\Plugins\Legacy\MessagePurgeMember;
use Chatom\Plugins\Legacy\Pruner;
use Chatom\Plugins\Legacy\SpaceSchemaContributor;
use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Spaces\Space;
use Illuminate\Contracts\Foundation\Application;
use LogicException;

/**
 * The only place a companion package may write into the core `chatom.*`
 * configuration or register a temporary core seam. Every method keeps the
 * "an explicit host setting wins" rule the providers used individually.
 *
 * @internal Temporary seam; replaced by the plugin registrar.
 */
#[Spi(kind: Spi::CALL, since: '1.0')]
final class LegacyRegistration
{
    /** @param class-string<ConfigSection> ...$sections */
    public static function configSections(Application $app, string ...$sections): void
    {
        SectionRegistrar::register($app, ...$sections);
    }

    /** @param class-string<MessageContribution> $contributor */
    public static function messageContribution(Application $app, string $contributor): void
    {
        $app->tag([$contributor], 'chatom.legacy.message-contributions');
    }

    /** @return iterable<MessageContribution> */
    public static function messageContributions(Application $app): iterable
    {
        return $app->tagged('chatom.legacy.message-contributions');
    }

    /** @return list<string> */
    public static function messageEagerLoads(Application $app, Space $space): array
    {
        $relations = [];
        foreach (self::messageContributions($app) as $contribution) {
            $relations = [...$relations, ...$contribution->eagerLoads($space)];
        }

        return array_values(array_unique($relations));
    }

    /** @param class-string<CapabilityEvaluator> $class */
    public static function capabilityEvaluator(Application $app, Capability $capability, string $class): void
    {
        $app->bind('chatom.legacy.capability.'.$capability->value, $class);
    }

    public static function capabilityEvaluatorFor(Application $app, Capability $capability): ?CapabilityEvaluator
    {
        $key = 'chatom.legacy.capability.'.$capability->value;

        return $app->bound($key) ? $app->make($key) : null;
    }

    public static function stage(Application $app, StageDefinition $stage): void
    {
        $app->instance('chatom.legacy.stages', [...self::stages($app), $stage]);
    }

    /** @return list<StageDefinition> */
    public static function stages(Application $app): array
    {
        return $app->bound('chatom.legacy.stages') ? $app->make('chatom.legacy.stages') : [];
    }

    /** @param class-string<SchemaComponent> $class */
    public static function schemaComponent(Application $app, string $class): void
    {
        $classes = self::schemaComponents($app);

        if (in_array($class, $classes, true)) {
            return;
        }

        if ($app->resolved(RuntimeDefinitions::class)) {
            throw new LogicException('Schema components must register before definitions are resolved.');
        }
        $app->instance('chatom.legacy.schema-components', [...$classes, $class]);
    }

    /** @return list<class-string<SchemaComponent>> */
    public static function schemaComponents(Application $app): array
    {
        return $app->bound('chatom.legacy.schema-components') ? $app->make('chatom.legacy.schema-components') : [];
    }

    public static function provideFeature(Application $app, string $feature): void
    {
        $features = self::providedFeatures($app);
        $app->instance('chatom.legacy.features', array_values(array_unique([...$features, $feature])));
    }

    /** @return list<string> */
    public static function providedFeatures(Application $app): array
    {
        return $app->bound('chatom.legacy.features') ? $app->make('chatom.legacy.features') : [];
    }

    /** @param class-string $model */
    public static function spaceEntity(Application $app, string $key, string $suffix, string $model): void
    {
        $entities = self::spaceEntities($app);
        $entities[$key] = [$suffix, $model];
        $app->instance('chatom.legacy.space-entities', $entities);
    }

    /** @return array<string,array{0:string,1:class-string}> */
    public static function spaceEntities(Application $app): array
    {
        return $app->bound('chatom.legacy.space-entities') ? $app->make('chatom.legacy.space-entities') : [];
    }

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

    /** @param class-string<MessagePurgeMember> $contributor */
    public static function purgeMember(Application $app, string $contributor): void
    {
        $app->tag([$contributor], 'chatom.legacy.purge');
    }

    /** @return iterable<MessagePurgeMember> */
    public static function purgeMembers(Application $app): iterable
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

    /** @param class-string<SpaceSchemaContributor> $contributor */
    public static function spaceSchema(Application $app, string $contributor): void
    {
        $app->tag([$contributor], 'chatom.legacy.space-schema');
    }

    /** @return iterable<SpaceSchemaContributor> */
    public static function spaceSchemas(Application $app): iterable
    {
        return $app->tagged('chatom.legacy.space-schema');
    }

    /** @param array<string, string> $values */
    public static function spaceTables(Application $app, array $values): void
    {
        foreach ($values as $key => $value) {
            if ($app['config']->get("chatom.table_names.{$key}") === null) {
                $app['config']->set("chatom.table_names.{$key}", $value);
            }
        }
    }

    /** @param array<string, string> $values */
    public static function spaceModels(Application $app, array $values): void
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
        self::addKeyed($app, 'chatom.nodes', $slug, $definition);
    }

    /** @param class-string $provider */
    public static function space(Application $app, string $provider): void
    {
        /** @var list<class-string> $spaces */
        $spaces = $app['config']->get('chatom.spaces', []);

        if (! in_array($provider, $spaces, true)) {
            $spaces[] = $provider;
            $app['config']->set('chatom.spaces', $spaces);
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
