<?php

declare(strict_types=1);

namespace Chatom\Plugins\Internal\Compilation;

use Chatom\Events\EventFamily;
use Chatom\Events\EventFamilyRegistry;
use Chatom\Outbox\Contracts\DeliveryHandler;
use Chatom\Outbox\Contracts\OutboxConsumer;
use Chatom\Outbox\Data\DeliveryDefinition;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use ReflectionClass;

/** @phpstan-import-type Declarations from PluginRegistrar */
final readonly class DeliveryCompiler
{
    /** Reserved now; owning core effect modules add their actual definitions when implemented. */
    public const array CORE_KEYS = ['core.broadcast', 'core.agent', 'core.audit', 'core.search', 'core.push', 'core.push.fanout'];

    public function __construct(private ContributionChecks $checks) {}

    /**
     * @param  array<string, array{class: string, manifest: PluginManifest, declarations: Declarations}>  $enabled
     * @return array{outboxConsumers: list<class-string>, eventFamilies: list<EventFamily>, telemetryLabels: array<string, list<string>>, deliveries: array<string, DeliveryDefinition>, deliveryOwners: array<string, string>}
     */
    public function compile(array $enabled): array
    {
        $deliveries = $deliveryOwners = [];
        foreach (self::CORE_KEYS as $key) {
            $this->checks->reserve('delivery', $key);
        }
        foreach ($enabled as $id => $node) {
            $declarations = $node['declarations'];

            foreach ($declarations['deliveries'] ?? [] as $definition) {
                if (! str_starts_with($definition->key, $id.'.')) {
                    $this->checks->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} delivery key must use its owner prefix";
                }
                $this->checks->checkClass($id, $node, 'deliveries', $definition->handler, DeliveryHandler::class);

                if (class_exists($definition->handler) && ! new ReflectionClass($definition->handler)->isInstantiable()) {
                    $this->checks->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} delivery handler must be concrete";
                }

                if (isset($deliveries[$definition->key])) {
                    $this->checks->problems[] = "PLUGIN_DUPLICATE_CONTRIBUTION delivery {$definition->key} ({$id})";
                } elseif ($this->checks->claim('delivery', $definition->key, $id)) {
                    $deliveries[$definition->key] = $definition;
                    $deliveryOwners[$definition->key] = $id;
                }
            }

            foreach ($declarations['outboxConsumers'] ?? [] as $class) {
                $this->checks->checkClass($id, $node, 'outboxConsumers', $class, OutboxConsumer::class);
            }

            foreach ($declarations['eventFamilies'] ?? [] as $family) {
                if ($family->owner !== $id || preg_match('/^'.preg_quote($id, '/').'\.[a-z][a-z0-9_-]*(?:\.[a-z][a-z0-9_-]*)*$/', $family->wireKey) !== 1 || $family->schema !== $family->wireKey || $family->schemaVersion < 1) {
                    $this->checks->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} eventFamily must use its owner, prefix and wire-key schema filename";

                    continue;
                }
                $resourceRoot = $node['manifest']->resourceRoot;
                $file = $resourceRoot === null ? null : $resourceRoot.'/contracts/events/'.$family->schema.'.json';

                if ($file === null || ! is_file($file)) {
                    $this->checks->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} eventFamily schema is missing from the resource root of the plugin";
                }
            }
        }

        $outboxConsumers = [];
        $eventFamilies = [];
        $telemetry = [];

        foreach (EventFamilyRegistry::withDefaults()->all() as $family) {
            $this->checks->reserve('event family', $family->family);
            $this->checks->reserve('event wire key', $family->wireKey);
        }

        foreach ($enabled as $id => $node) {
            $declarations = $node['declarations'];

            foreach ($declarations['outboxConsumers'] ?? [] as $value) {
                if (in_array($value, $outboxConsumers, true)) {
                    continue;
                }

                if (class_exists($value)) {
                    $outboxConsumers[] = $value;
                }
            }

            foreach ($declarations['eventFamilies'] ?? [] as $family) {
                if ($this->checks->claim('event family', $family->family, $id)) {
                    $this->checks->claim('event wire key', $family->wireKey, $id);
                    $eventFamilies[] = $family;
                }
            }

            foreach ($declarations['telemetryLabels'] ?? [] as [$label, $values]) {
                $telemetry[$label] = array_values(array_unique([...($telemetry[$label] ?? []), ...$values]));
            }
        }

        ksort($telemetry, SORT_STRING);
        ksort($deliveries, SORT_STRING);
        ksort($deliveryOwners, SORT_STRING);

        return [
            'outboxConsumers' => $outboxConsumers,
            'eventFamilies' => $eventFamilies,
            'telemetryLabels' => $telemetry,
            'deliveries' => $deliveries,
            'deliveryOwners' => $deliveryOwners,
        ];
    }
}
