<?php

declare(strict_types=1);

namespace Chatom\Plugins;

use Chatom\Attributes\Spi;
use Chatom\Capabilities\Contracts\CapabilityEvaluator;
use Chatom\Capabilities\Enums\Capability;
use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Internal\Services\SectionRegistrar;
use Chatom\Diagnostics\Contracts\HealthCheck;
use Chatom\Documents\Internal\LegacyNodeDefinition;
use Chatom\Messages\Contracts\MessageContributor;
use Chatom\Messages\Contracts\MessagePurgeMember;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Outbox\Contracts\OutboxConsumer;
use Chatom\Plugins\Internal\LegacyBridge;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Retention\Contracts\RetentionPruner;
use Chatom\Schema\Contracts\SchemaComponent;
use Illuminate\Contracts\Foundation\Application;
use LogicException;

/**
 * Temporary registration bridge for companions not yet moved to a Plugin (removed in PLAN3.P08.5). Declarations are
 * recorded in the LegacyBridge under the calling class, which the plugin graph compiler treats as a pseudo-plugin
 * "legacy.<sha8(class)>": the same duplicate checks apply and core reads every contribution from the graph.
 *
 * The config-writing methods (spaceModels, defaultDriver, channelType, space) still write host config
 * with "an explicit host setting wins" (D06, D-P08-X3). Call from a provider's register(); declarations made after
 * RuntimeDefinitions are resolved apply only after DefinitionsReset (schema components are refused).
 *
 * @internal Temporary seam; replaced by Plugins::add() and the PluginRegistrar.
 */
#[Spi(kind: Spi::CALL, since: '1.0')]
final class LegacyRegistration
{
    /** @param class-string<ConfigSection> ...$sections */
    public static function configSections(Application $app, string ...$sections): void
    {
        $owner = self::owner();
        SectionRegistrar::bindSettings($app, ...$sections);
        foreach ($sections as $section) {
            LegacyBridge::recordOnce($app, $owner, 'config', $section);
        }
    }

    /** @param class-string<MessageContributor> $contributor */
    public static function messageContribution(Application $app, string $contributor): void
    {
        LegacyBridge::recordOnce($app, self::owner(), 'messageContributors', $contributor);
    }

    /** @return list<MessageContributor> */
    public static function messageContributions(Application $app): array
    {
        return $app->make(PluginContributions::class)->messageContributors();
    }

    /** @param class-string<CapabilityEvaluator> $class */
    public static function capabilityEvaluator(Application $app, Capability $capability, string $class): void
    {
        LegacyBridge::recordOnce($app, self::owner(), 'capabilityEvaluators', [$capability->value, $class]);
    }

    public static function stage(Application $app, StageDefinition $stage): void
    {
        LegacyBridge::record($app, self::owner(), 'stages', $stage);
    }

    /** @param class-string<SchemaComponent> $class */
    public static function schemaComponent(Application $app, string $class): void
    {
        if (in_array($class, self::schemaComponents($app), true)) {
            return;
        }

        if ($app->resolved(RuntimeDefinitions::class)) {
            throw new LogicException('Schema components must register before definitions are resolved.');
        }
        LegacyBridge::record($app, self::owner(), 'schema', $class);
    }

    /** @return list<class-string<SchemaComponent>> components registered through this bridge */
    public static function schemaComponents(Application $app): array
    {
        /** @var list<class-string<SchemaComponent>> */
        return LegacyBridge::all($app, 'schema');
    }

    public static function provideFeature(Application $app, string $feature): void
    {
        LegacyBridge::recordOnce($app, self::owner(), 'features', $feature);
    }

    /** @param class-string $model */
    public static function spaceEntity(Application $app, string $key, string $suffix, string $model): void
    {
        LegacyBridge::recordOnce($app, self::owner(), 'spaceEntities', [$key, $suffix, $model]);
    }

    /** @param class-string<OutboxConsumer> $contributor */
    public static function outboxConsumer(Application $app, string $contributor): void
    {
        LegacyBridge::recordOnce($app, self::owner(), 'outboxConsumers', $contributor);
    }

    /** @param class-string<MessagePurgeMember> $contributor */
    public static function purgeMember(Application $app, string $contributor): void
    {
        LegacyBridge::recordOnce($app, self::owner(), 'purgeMembers', $contributor);
    }

    /** @return list<MessagePurgeMember> */
    public static function purgeMembers(Application $app): array
    {
        return $app->make(PluginContributions::class)->purgeMembers();
    }

    /** @param class-string<RetentionPruner> $contributor */
    public static function pruner(Application $app, string $contributor): void
    {
        LegacyBridge::recordOnce($app, self::owner(), 'pruners', $contributor);
    }

    /** @param class-string<HealthCheck> $contributor */
    public static function doctorSlice(Application $app, string $contributor): void
    {
        LegacyBridge::recordOnce($app, self::owner(), 'healthChecks', $contributor);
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

    /** @param list<string> $values */
    public static function telemetryLabelValues(Application $app, string $key, array $values): void
    {
        LegacyBridge::recordOnce($app, self::owner(), 'telemetryLabels', [$key, array_values(array_unique($values))]);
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

    /**
     * Declare a document node; the array keys are version, payload, interactive, storage (a NodeStorage value), reference_policy, handler, node_kind and model.
     *
     * @param  array<string, mixed>  $definition
     */
    public static function extension(Application $app, string $slug, array $definition): void
    {
        [$node, $payload] = LegacyNodeDefinition::fromArray($slug, $definition);
        LegacyBridge::recordOnce($app, self::owner(), 'nodes', $node);

        if ($payload !== null) {
            LegacyBridge::recordOnce($app, self::owner(), 'nodePayloads', [$slug, $payload]);
        }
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

    /** The class (or, outside a class, the file) that called the public method: the pseudo-plugin it belongs to. */
    private static function owner(): string
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3);

        return $trace[2]['class'] ?? 'file:'.($trace[1]['file'] ?? 'unknown');
    }
}
