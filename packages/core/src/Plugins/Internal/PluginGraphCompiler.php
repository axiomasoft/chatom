<?php

declare(strict_types=1);

namespace Chatom\Plugins\Internal;

use Chatom\Documents\Internal\LinkCardCodec;
use Chatom\Documents\NodeDefinition;
use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\Exceptions\InvalidPluginException;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Plugins\Internal\Compilation\CapabilitiesDriversCompiler;
use Chatom\Plugins\Internal\Compilation\ChannelsCompiler;
use Chatom\Plugins\Internal\Compilation\ConfigSchemaCompiler;
use Chatom\Plugins\Internal\Compilation\ContentCompiler;
use Chatom\Plugins\Internal\Compilation\ContributionChecks;
use Chatom\Plugins\Internal\Compilation\DeliveryCompiler;
use Chatom\Plugins\Internal\Compilation\DiagnosticsCompiler;
use Chatom\Plugins\Internal\Compilation\HttpCompiler;
use Chatom\Plugins\Internal\Compilation\OperationsStagesCompiler;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Schema\Internal\Components\AuditSchemaComponent;
use Chatom\Schema\Internal\Components\CoreSchemaComponent;
use Chatom\Schema\Internal\Components\RegistrySchemaComponent;
use ReflectionClass;

/**
 * Compiles the registered plugins into one CompiledPluginGraph:
 *
 *   1. instantiate each class with `new $class()` and collect manifest + registrar declarations;
 *   2. validate ids, disabled ids, namespaces and contribution keys — every problem
 *      of every plugin is reported in one InvalidPluginGraphException, sorted;
 *   3. order the enabled plugins by id (plugins never name each other, so there are no edges);
 *   4. merge their contributions in that order.
 *
 * No container or config access; checks schema files under the resource root of each manifest.
 * The registration order never matters.
 *
 * @phpstan-import-type Declarations from PluginRegistrar
 */
final class PluginGraphCompiler
{
    /** Core contributions compiled into every graph; not a plugin. @var list<class-string<SchemaComponent>> */
    public const array CORE_SCHEMA_COMPONENTS = [CoreSchemaComponent::class, AuditSchemaComponent::class, RegistrySchemaComponent::class];

    /** @var list<string> */
    private array $problems = [];

    /**
     * Built-in document nodes compiled into every graph; not a plugin.
     *
     * @return list<NodeDefinition>
     */
    public static function coreNodes(): array
    {
        return [NodeDefinition::make('chatom.link-card')->codec(LinkCardCodec::class)];
    }

    /**
     * @param  list<class-string>  $plugins  Plugins::registered()
     * @param  list<string>  $disabled  chatom.plugins.disabled
     *
     * @throws InvalidPluginException a plugin class or manifest is malformed
     * @throws InvalidPluginGraphException
     */
    public function compile(array $plugins, array $disabled = [], string $key = ''): CompiledPluginGraph
    {
        $this->problems = [];
        $nodes = $this->nodes($plugins);
        $disabled = array_values(array_unique($disabled));
        sort($disabled, SORT_STRING);

        foreach ($disabled as $id) {
            if (! isset($nodes[$id])) {
                $this->problems[] = "PLUGIN_UNKNOWN_DISABLED {$id}";
            }
        }

        $enabled = array_diff_key($nodes, array_flip($disabled));
        $order = array_keys($enabled);
        sort($order, SORT_STRING);

        $resourceRoots = $databases = [];
        foreach ($enabled as $id => $node) {
            $resourceRoots[$id] = $node['manifest']->resourceRoot;
            $databases[$id] = $node['manifest']->databases;
        }

        $checks = new ContributionChecks($this->problems);
        $contributions = [
            ...new ConfigSchemaCompiler($checks)->compile($enabled),
            ...new OperationsStagesCompiler($checks)->compile($enabled),
            ...new ChannelsCompiler($checks)->compile($enabled),
            ...new CapabilitiesDriversCompiler($checks)->compile($enabled),
            ...new HttpCompiler($checks)->compile($enabled),
            ...new DiagnosticsCompiler($checks)->compile($enabled),
            ...new DeliveryCompiler($checks)->compile($enabled),
            ...new ContentCompiler($checks)->compile($enabled),
        ];
        $graph = new CompiledPluginGraph(
            ...$contributions,
            key: $key,
            order: $order,
            resourceRoots: $resourceRoots,
            databases: $databases,
            disabled: $disabled,
            pluginClasses: array_map(static fn (array $node): string => $node['class'], $enabled),
        );

        if ($this->problems !== []) {
            throw InvalidPluginGraphException::fromProblems($this->problems);
        }

        return $graph;
    }

    /**
     * PLUGIN_DATABASE: every space connection driver must be supported by each enabled plugin that limits databases.
     *
     * @param  array<string, string>  $spaceDrivers  space id => database driver
     *
     * @throws InvalidPluginGraphException
     */
    public static function assertDatabases(CompiledPluginGraph $graph, array $spaceDrivers): void
    {
        $problems = [];
        foreach ($graph->databases as $id => $databases) {
            if ($databases === []) {
                continue;
            }
            foreach ($spaceDrivers as $space => $driver) {
                if (! in_array($driver, $databases, true)) {
                    $problems[] = "PLUGIN_DATABASE {$id} does not support [{$driver}] of space [{$space}] (supports ".implode(', ', $databases).')';
                }
            }
        }

        if ($problems !== []) {
            throw InvalidPluginGraphException::fromProblems($problems);
        }
    }

    /**
     * NODE_CHILD_STATE: the `schemaComponent` id of a child-state node must be the id of a schema component of the
     * same plugin. Needs the built components (an id comes from an instance), so the definitions loader runs it after
     * building them.
     *
     * @param  list<SchemaComponent>  $components  built from `$graph->schemaComponents`, same order
     *
     * @throws InvalidPluginGraphException
     */
    public static function assertNodeSchemas(CompiledPluginGraph $graph, array $components): void
    {
        $ids = [];
        foreach ($graph->schemaComponents as $index => $class) {
            if (isset($components[$index], $graph->schemaOwners[$class])) {
                $ids[$graph->schemaOwners[$class]][] = $components[$index]->id();
            }
        }
        $problems = [];
        foreach ($graph->nodes as $slug => $definition) {
            $owner = $graph->nodeOwners[$slug] ?? 'core';

            if ($definition->schemaComponent === null || in_array($definition->schemaComponent, $ids[$owner] ?? [], true)) {
                continue;
            }
            $problems[] = "NODE_CHILD_STATE {$owner} node {$slug} schemaComponent [{$definition->schemaComponent}] is not a schema component of the plugin (it has: ".implode(', ', $ids[$owner] ?? ['none']).')';
        }

        if ($problems !== []) {
            throw InvalidPluginGraphException::fromProblems($problems);
        }
    }

    /** Segment an operation id of the plugin starts with: 'chatom.forum' → 'forum', 'acme.badge' → 'badge'. */
    public static function operationSegment(string $pluginId): string
    {
        $parts = explode('.', $pluginId);

        return end($parts);
    }

    /**
     * @param  list<class-string>  $plugins
     * @return array<string, array{class: string, manifest: PluginManifest, declarations: Declarations}>
     */
    private function nodes(array $plugins): array
    {
        $nodes = [];
        $classes = [];
        sort($plugins, SORT_STRING);

        foreach ($plugins as $class) {
            $plugin = $this->instantiate($class);
            $manifest = $plugin->manifest();
            $registrar = new PluginRegistrar($manifest->id);
            $plugin->register($registrar);
            $classes[$manifest->id][] = $class;

            if (count($classes[$manifest->id]) > 1) {
                $this->problems[] = "PLUGIN_DUPLICATE_ID {$manifest->id} (".implode(', ', $classes[$manifest->id]).')';

                continue;
            }

            if ($this->reserved($manifest->id) && ! str_starts_with($class, 'Chatom\\')) {
                $this->problems[] = "PLUGIN_RESERVED_ID {$manifest->id} ({$class})";
            }

            $nodes[$manifest->id] = ['class' => $class, 'manifest' => $manifest, 'declarations' => $registrar->declarations()];
        }

        ksort($nodes, SORT_STRING);

        return $nodes;
    }

    private function reserved(string $id): bool
    {
        return str_starts_with($id, 'chatom.') || str_starts_with($id, 'core') || str_starts_with($id, 'legacy.');
    }

    /** @param class-string $class */
    private function instantiate(string $class): Plugin
    {
        if (! is_a($class, Plugin::class, true)) {
            throw InvalidPluginException::notAPlugin($class);
        }
        $reflection = new ReflectionClass($class);

        if (! $reflection->isInstantiable() || ($reflection->getConstructor()?->getNumberOfRequiredParameters() ?? 0) > 0) {
            throw InvalidPluginException::constructor($class);
        }

        return new $class;
    }
}
