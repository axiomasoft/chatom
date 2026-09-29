<?php

declare(strict_types=1);

namespace Chatom\Capabilities\Internal\Services;

use Chatom\Capabilities\Enums\Capability;
use Chatom\Capabilities\Enums\CapabilityState;
use Chatom\Capabilities\Internal\CapabilityRegistry;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Documents\ExtensionRegistry;
use Chatom\Plugins\LegacyRegistration;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Illuminate\Database\Eloquent\Model;

/**
 * Pure compile-time capability map (P03.5). No database or network.
 */
final class CapabilityCompiler
{
    /**
     * @param  array<string, mixed>  $config
     */
    public static function compile(SpaceRegistry $spaces, ExtensionRegistry $nodes, array $config): CapabilityRegistry
    {
        $compiled = [];

        foreach ($spaces->all() as $id => $space) {
            $compiled[$id] = self::forSpace(
                spaceId: $id,
                space: $space,
                nodes: $nodes,
                config: $config,
            );
        }

        $registry = new CapabilityRegistry($compiled);
        self::assertNoMisconfigured($registry);

        return $registry;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public static function forSpace(
        string $spaceId,
        Space $space,
        ExtensionRegistry $nodes,
        array $config,
    ): SpaceCapabilities {
        return new SpaceCapabilities(
            spaceId: $spaceId,
            states: [
                Capability::Attachments->value => self::evaluated(Capability::Attachments, $space, $config),
                Capability::Reactions->value => self::featureBacked(
                    space: $space,
                    feature: 'reactions',
                    modelKey: 'reaction',
                    config: $config,
                ),
                Capability::Pins->value => self::featureBacked(
                    space: $space,
                    feature: 'pins',
                    modelKey: 'pin',
                    config: $config,
                ),
                Capability::ExtensionChildStorage->value => self::extensionChildStorage(nodes: $nodes),
            ],
        );
    }

    /** @param array<string, mixed> $config */
    private static function evaluated(Capability $capability, Space $space, array $config): CapabilityState
    {
        $evaluator = LegacyRegistration::capabilityEvaluatorFor(app(), $capability);

        return $evaluator?->state($space, $config) ?? ($space->featureEnabled($capability->value) ? CapabilityState::Absent : CapabilityState::Disabled);
    }

    public static function assertNoMisconfigured(CapabilityRegistry $registry): void
    {
        foreach ($registry->all() as $spaceId => $capabilities) {
            foreach ($capabilities->all() as $name => $state) {
                if ($state === CapabilityState::Misconfigured) {
                    throw InvalidConfigurationException::forMessage(
                        "Space [{$spaceId}] capability [{$name}] is misconfigured for this generation.",
                    );
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $config
     */
    /**
     * @param  array<string, mixed>  $config
     */
    private static function featureBacked(
        Space $space,
        string $feature,
        string $modelKey,
        array $config,
    ): CapabilityState {
        if (! $space->featureEnabled($feature)) {
            return CapabilityState::Disabled;
        }

        return self::modelConfigured(modelKey: $modelKey, config: $config)
            ? CapabilityState::Enabled
            : CapabilityState::Misconfigured;
    }

    private static function extensionChildStorage(ExtensionRegistry $nodes): CapabilityState
    {
        foreach ($nodes->all() as $definition) {
            if (! $definition->usesChildTable()) {
                continue;
            }

            if ($definition->model === null) {
                return CapabilityState::Misconfigured;
            }

            if (! is_a($definition->model, Model::class, true)) {
                return CapabilityState::Misconfigured;
            }

            return CapabilityState::Enabled;
        }

        return CapabilityState::Disabled;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private static function modelConfigured(string $modelKey, array $config): bool
    {
        $models = is_array($config['models'] ?? null) ? $config['models'] : [];
        $class = $models[$modelKey] ?? null;

        return is_string($class) && $class !== '' && class_exists($class);
    }
}
