<?php

declare(strict_types=1);

namespace Chatom\Capabilities;

use Chatom\Exceptions\Configuration\InvalidConfigurationException;
use Chatom\Models\Attachments\Attachment;
use Chatom\Panels\Panel;
use Chatom\Panels\PanelRegistry;
use Chatom\Support\ExtensionRegistry;
use Illuminate\Database\Eloquent\Model;

/**
 * Pure compile-time capability map (P03.5). No database or network.
 */
final class CapabilityCompiler
{
    /**
     * @param  array<string, mixed>  $config
     */
    public static function compile(PanelRegistry $panels, ExtensionRegistry $extensions, array $config): CapabilityRegistry
    {
        $compiled = [];

        foreach ($panels->all() as $id => $panel) {
            $compiled[$id] = self::forPanel(
                panelId: $id,
                panel: $panel,
                extensions: $extensions,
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
    public static function forPanel(
        string $panelId,
        Panel $panel,
        ExtensionRegistry $extensions,
        array $config,
    ): PanelCapabilities {
        return new PanelCapabilities(
            panelId: $panelId,
            states: [
                Capability::Attachments->value => self::attachments(panel: $panel, config: $config),
                Capability::Reactions->value => self::featureBacked(
                    panel: $panel,
                    feature: 'reactions',
                    modelKey: 'reaction',
                    config: $config,
                ),
                Capability::Pins->value => self::featureBacked(
                    panel: $panel,
                    feature: 'pins',
                    modelKey: 'pin',
                    config: $config,
                ),
                Capability::ExtensionChildStorage->value => self::extensionChildStorage(extensions: $extensions),
            ],
        );
    }

    public static function assertNoMisconfigured(CapabilityRegistry $registry): void
    {
        foreach ($registry->all() as $panelId => $capabilities) {
            foreach ($capabilities->all() as $name => $state) {
                if ($state === CapabilityState::Misconfigured) {
                    throw new InvalidConfigurationException(
                        "Panel [{$panelId}] capability [{$name}] is misconfigured for this generation.",
                    );
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private static function attachments(Panel $panel, array $config): CapabilityState
    {
        if (! $panel->featureEnabled('attachments')) {
            return CapabilityState::Disabled;
        }

        $models = is_array($config['models'] ?? null) ? $config['models'] : [];
        $class = $models['attachment'] ?? null;

        if ($class === Attachment::class && ! class_exists($class)) {
            return CapabilityState::Absent;
        }

        return self::modelConfigured(modelKey: 'attachment', config: $config)
            ? CapabilityState::Enabled
            : CapabilityState::Misconfigured;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private static function featureBacked(
        Panel $panel,
        string $feature,
        string $modelKey,
        array $config,
    ): CapabilityState {
        if (! $panel->featureEnabled($feature)) {
            return CapabilityState::Disabled;
        }

        return self::modelConfigured(modelKey: $modelKey, config: $config)
            ? CapabilityState::Enabled
            : CapabilityState::Misconfigured;
    }

    private static function extensionChildStorage(ExtensionRegistry $extensions): CapabilityState
    {
        foreach ($extensions->all() as $definition) {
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
