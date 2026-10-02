<?php

declare(strict_types=1);

namespace Chatom\Plugins\Internal;

use Chatom\Attributes\Spi;
use Chatom\Capabilities\Contracts\CapabilityEvaluator;
use Chatom\Capabilities\Data\CapabilityDefinition;
use Chatom\Capabilities\Enums\Capability;
use Chatom\Channels\Data\ChannelTypeDefinition;
use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Configuration\Internal\Services\ConfigurationCompiler;
use Chatom\Diagnostics\Contracts\HealthCheck;
use Chatom\Events\EventFamily;
use Chatom\Events\EventFamilyRegistry;
use Chatom\Messages\Contracts\MessageContributor;
use Chatom\Messages\Contracts\MessagePurgeMember;
use Chatom\Operations\Contracts\ReceiptPolicy;
use Chatom\Operations\Pipeline\OperationDefinition;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Outbox\Contracts\OutboxConsumer;
use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\Exceptions\InvalidPluginException;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Retention\Contracts\RetentionPruner;
use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Schema\Internal\Components\AuditSchemaComponent;
use Chatom\Schema\Internal\Components\CoreSchemaComponent;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Storage\Contracts\DriverFactory;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use ReflectionClass;

/**
 * Compiles the registered plugins (and the LegacyBridge pseudo-plugins) into one CompiledPluginGraph:
 *
 *   1. instantiate each class with `new $class()` and collect manifest + registrar declarations;
 *   2. validate ids, disabled ids, requires/optional edges, namespaces and contribution keys — every problem
 *      of every plugin is reported in one InvalidPluginGraphException, sorted;
 *   3. order the enabled plugins topologically (requires ∪ present optional), ties broken by id;
 *   4. merge their contributions in that order.
 *
 * Pure apart from autoloading: no container, no config, no I/O. The registration order never matters.
 */
final class PluginGraphCompiler
{
    /** @var list<string> */
    public const array DRIVER_TYPES = ['storage', 'push', 'search', 'presence', 'broadcast'];

    /** Core contributions compiled into every graph; not a plugin. @var list<class-string<SchemaComponent>> */
    public const array CORE_SCHEMA_COMPONENTS = [CoreSchemaComponent::class, AuditSchemaComponent::class];

    /** Class-string contributions: registrar kind => required parent type. */
    private const array CLASS_KINDS = [
        'config' => ConfigSection::class,
        'schema' => SchemaComponent::class,
        'spaces' => ChatSpaceProvider::class,
        'commands' => Command::class,
        'rebuilders' => ProjectionRebuilder::class,
        'healthChecks' => HealthCheck::class,
        'pruners' => RetentionPruner::class,
        'purgeMembers' => MessagePurgeMember::class,
        'outboxConsumers' => OutboxConsumer::class,
        'messageContributors' => MessageContributor::class,
    ];

    /** @var list<string> */
    private array $problems = [];

    /**
     * @param  list<class-string>  $plugins  Plugins::registered()
     * @param  array<string, array<string, list<mixed>>>  $legacy  LegacyBridge::declarations()
     * @param  list<string>  $disabled  chatom.plugins.disabled
     *
     * @throws InvalidPluginException a plugin class or manifest is malformed
     * @throws InvalidPluginGraphException
     */
    public function compile(array $plugins, array $legacy = [], array $disabled = [], string $key = ''): CompiledPluginGraph
    {
        $this->problems = [];
        $nodes = $this->nodes($plugins, $legacy);
        $disabled = array_values(array_unique($disabled));
        sort($disabled, SORT_STRING);

        foreach ($disabled as $id) {
            if (! isset($nodes[$id])) {
                $this->problems[] = "PLUGIN_UNKNOWN_DISABLED {$id}";
            }
        }

        $enabled = array_diff_key($nodes, array_flip($disabled));
        $dependencies = $this->dependencies($nodes, $enabled, $disabled);
        $order = $this->order($dependencies);

        foreach ($enabled as $id => $node) {
            $this->checkContributions($id, $node);
        }

        $graph = $this->merge($key, $order, $enabled, $disabled);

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

    /** Segment an operation id of the plugin starts with: 'chatom.forum' → 'forum', 'acme.badge' → 'badge'. */
    public static function operationSegment(string $pluginId): string
    {
        $parts = explode('.', $pluginId);

        return end($parts);
    }

    /**
     * @param  list<class-string>  $plugins
     * @param  array<string, array<string, list<mixed>>>  $legacy
     * @return array<string, array{class: string, manifest: PluginManifest, declarations: array<string, list<mixed>>, legacy: bool}>
     */
    private function nodes(array $plugins, array $legacy): array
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

            $nodes[$manifest->id] = ['class' => $class, 'manifest' => $manifest, 'declarations' => $registrar->declarations(), 'legacy' => false];
        }

        foreach ($legacy as $owner => $declarations) {
            $id = LegacyBridge::pluginId($owner);

            if (isset($nodes[$id])) {
                $this->problems[] = "PLUGIN_DUPLICATE_ID {$id} ({$nodes[$id]['class']}, {$owner})";

                continue;
            }
            $nodes[$id] = [
                'class' => $owner,
                'manifest' => new PluginManifest($id, 'axiomasoft/chatom'),
                'declarations' => $this->legacyDeclarations($declarations),
                'legacy' => true,
            ];
        }

        ksort($nodes, SORT_STRING);

        return $nodes;
    }

    /**
     * A class of the core package (not another first-party package) marked #[Spi].
     *
     * @param  ReflectionClass<object>  $class
     */
    private function isCoreSpi(ReflectionClass $class): bool
    {
        $core = dirname((string) new ReflectionClass(Plugin::class)->getFileName(), 3).DIRECTORY_SEPARATOR;

        return str_starts_with($class->getName(), 'Chatom\\')
            && str_starts_with((string) $class->getFileName(), $core)
            && $class->getAttributes(Spi::class) !== [];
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

    /**
     * LegacyRegistration features and capability evaluators become capability definitions.
     *
     * @param  array<string, list<mixed>>  $declarations
     * @return array<string, list<mixed>>
     */
    private function legacyDeclarations(array $declarations): array
    {
        $evaluators = [];
        foreach ($declarations['capabilityEvaluators'] ?? [] as [$capability, $evaluator]) {
            $evaluators[$capability] = $evaluator;
        }
        $ids = array_values(array_unique([...($declarations['features'] ?? []), ...array_keys($evaluators)]));
        foreach ($ids as $id) {
            $declarations['capabilities'][] = new CapabilityDefinition(
                id: $id,
                evaluator: $evaluators[$id] ?? null,
                defaultEnabled: in_array($id, $declarations['features'] ?? [], true),
            );
        }
        unset($declarations['features'], $declarations['capabilityEvaluators']);

        return $declarations;
    }

    /**
     * Edges of the enabled plugins: requires (must be registered and enabled) ∪ optional present and enabled.
     *
     * @param  array<string, array{class: string, manifest: PluginManifest, declarations: array<string, list<mixed>>, legacy: bool}>  $nodes
     * @param  array<string, array{class: string, manifest: PluginManifest, declarations: array<string, list<mixed>>, legacy: bool}>  $enabled
     * @param  list<string>  $disabled
     * @return array<string, list<string>> plugin id => ids it depends on
     */
    private function dependencies(array $nodes, array $enabled, array $disabled): array
    {
        $dependencies = [];
        foreach ($enabled as $id => $node) {
            $dependencies[$id] = [];
            foreach ($node['manifest']->requires as $required) {
                if (! isset($nodes[$required])) {
                    $this->problems[] = "PLUGIN_REQUIRES_MISSING {$id} → {$required}";
                } elseif (in_array($required, $disabled, true)) {
                    $this->problems[] = "PLUGIN_REQUIRES_DISABLED {$id} → {$required}";
                } else {
                    $dependencies[$id][] = $required;
                }
            }
            foreach ($node['manifest']->optional as $optional) {
                if (isset($enabled[$optional])) {
                    $dependencies[$id][] = $optional;
                }
            }
            $dependencies[$id] = array_values(array_unique($dependencies[$id]));
            sort($dependencies[$id], SORT_STRING);
        }

        return $dependencies;
    }

    /**
     * Kahn's algorithm, dependencies first, ready ids taken in strcmp order.
     *
     * @param  array<string, list<string>>  $dependencies
     * @return list<string>
     */
    private function order(array $dependencies): array
    {
        $remaining = $dependencies;
        $order = [];

        while ($remaining !== []) {
            $ready = array_keys(array_filter(
                $remaining,
                static fn (array $deps): bool => array_diff($deps, $order) === [],
            ));

            if ($ready === []) {
                $this->problems[] = 'PLUGIN_CYCLE '.implode(' → ', $this->cycle($remaining));

                break;
            }
            sort($ready, SORT_STRING);
            $order[] = $ready[0];
            unset($remaining[$ready[0]]);
        }

        return $order;
    }

    /**
     * The first cycle reached from the smallest blocked id, e.g. [acme.a, acme.b, acme.a].
     *
     * @param  array<string, list<string>>  $remaining
     * @return list<string>
     */
    private function cycle(array $remaining): array
    {
        $ids = array_keys($remaining);
        sort($ids, SORT_STRING);
        $path = [$ids[0]];

        while (true) {
            $next = null;
            foreach ($remaining[end($path)] ?? [] as $dependency) {
                if (isset($remaining[$dependency])) {
                    $next = $dependency;

                    break;
                }
            }

            if ($next === null) {
                return $path;
            }
            $seen = array_search($next, $path, true);

            if ($seen !== false) {
                return [...array_slice($path, $seen), $next];
            }
            $path[] = $next;
        }
    }

    /** @param  array{class: string, manifest: PluginManifest, declarations: array<string, list<mixed>>, legacy: bool}  $node */
    private function checkContributions(string $id, array $node): void
    {
        $declarations = $node['declarations'];

        foreach (self::CLASS_KINDS as $kind => $parent) {
            foreach ($declarations[$kind] ?? [] as $class) {
                $this->checkClass($id, $node, $kind, $class, $parent);
            }
        }

        foreach ($declarations['stages'] ?? [] as $stage) {
            if (! $stage instanceof StageDefinition) {
                $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} stage";

                continue;
            }

            if ($stage->handler !== null) {
                $this->checkNamespace($id, $node, 'stage', $stage->handler);
            }
        }

        foreach ($declarations['operations'] ?? [] as $operation) {
            if (! $operation instanceof OperationDefinition) {
                $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} operation";

                continue;
            }
            $segment = self::operationSegment($id);

            if (! str_starts_with($operation->id, $segment.'.')) {
                $this->problems[] = "PLUGIN_FOREIGN_OPERATION {$id} operation {$operation->id} must start with \"{$segment}.\"";
            }

            if ($operation->command === null || ! class_exists($operation->command)) {
                $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} operation {$operation->id} names no command class";
            } else {
                $this->checkNamespace($id, $node, 'operation', $operation->command);
            }

            if ($operation->receipts !== null) {
                $this->checkClass($id, $node, 'operation', $operation->receipts, ReceiptPolicy::class);
            }
        }

        foreach ($declarations['capabilities'] ?? [] as $capability) {
            if (! $capability instanceof CapabilityDefinition || preg_match('/^[a-z][a-z0-9_]*$/', $capability->id) !== 1) {
                $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} capability";

                continue;
            }

            if ($capability->evaluator !== null) {
                $this->checkClass($id, $node, 'capability', $capability->evaluator, CapabilityEvaluator::class);
            }
        }

        foreach ($declarations['drivers'] ?? [] as [$type, $name, $factory]) {
            if (! in_array($type, self::DRIVER_TYPES, true) || preg_match('/^[a-z][a-z0-9_-]*$/', (string) $name) !== 1) {
                $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} driver {$type}:{$name}";

                continue;
            }
            $this->checkClass($id, $node, 'driver', $factory, DriverFactory::class);
        }

        foreach ($declarations['spaceEntities'] ?? [] as [, , $model]) {
            $this->checkClass($id, $node, 'spaceEntity', $model, Model::class);
        }

        foreach ($declarations['routes'] ?? [] as $file) {
            if (! is_string($file) || preg_match('#^(?:/|[A-Za-z]:[\\\\/]|\\\\\\\\)#', $file) !== 1 || ! is_file($file)) {
                $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} routes ".(is_string($file) ? $file : get_debug_type($file)).' is not an absolute path to a file';
            }
        }

        foreach ($declarations['channelTypes'] ?? [] as [$key, $type]) {
            if (! $type instanceof ChannelTypeDefinition || preg_match('/^[a-z][a-z0-9_]*$/', (string) $key) !== 1) {
                $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} channelType {$key}";
            }
        }

        foreach ($declarations['eventFamilies'] ?? [] as $family) {
            if (! $family instanceof EventFamily) {
                $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} eventFamily";
            }
        }
    }

    /** @param  array{class: string, manifest: PluginManifest, declarations: array<string, list<mixed>>, legacy: bool}  $node */
    private function checkClass(string $id, array $node, string $kind, mixed $class, string $parent): void
    {
        if (! is_string($class) || ! is_a($class, $parent, true)) {
            $name = is_string($class) ? $class : get_debug_type($class);
            $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} {$kind} {$name} is not a {$parent}";

            return;
        }
        $this->checkNamespace($id, $node, $kind, $class);
    }

    /**
     * D-P08-07: a contributed class lives under the plugin's namespace root (its first two segments) or is a core
     * #[Spi] class. LegacyBridge pseudo-plugins are exempt: they are not plugins and disappear in P08.5.
     *
     * @param  array{class: string, manifest: PluginManifest, declarations: array<string, list<mixed>>, legacy: bool}  $node
     */
    private function checkNamespace(string $id, array $node, string $kind, string $class): void
    {
        if ($node['legacy']) {
            return;
        }
        $segments = explode('\\', ltrim($node['class'], '\\'));
        $root = implode('\\', array_slice($segments, 0, max(1, min(2, count($segments) - 1)))).'\\';
        $class = ltrim($class, '\\');

        if (str_starts_with($class, $root)) {
            return;
        }

        if ((class_exists($class) || interface_exists($class)) && $this->isCoreSpi(new ReflectionClass($class))) {
            return;
        }

        $this->problems[] = "PLUGIN_FOREIGN_NAMESPACE {$id} {$kind} {$class} is outside {$root}";
    }

    /**
     * @param  list<string>  $order
     * @param  array<string, array{class: string, manifest: PluginManifest, declarations: array<string, list<mixed>>, legacy: bool}>  $enabled
     * @param  list<string>  $disabled
     */
    private function merge(string $key, array $order, array $enabled, array $disabled): CompiledPluginGraph
    {
        $owners = [];
        foreach (EventFamilyRegistry::withDefaults()->all() as $family) {
            $owners['event family'][$family->family] = 'core';
        }
        foreach ([Capability::Reactions, Capability::Pins, Capability::ExtensionChildStorage] as $capability) {
            $owners['capability'][$capability->value] = 'core';
        }
        foreach (ConfigurationCompiler::DRIVER_FALLBACKS as $type => $builtin) {
            $owners['driver']["{$type}:{$builtin}"] = 'core';
        }
        $claim = function (string $kind, string $contribution, string $id) use (&$owners): bool {
            $existing = $owners[$kind][$contribution] ?? null;

            if ($existing !== null && $existing !== $id) {
                $this->problems[] = "PLUGIN_DUPLICATE_CONTRIBUTION {$kind} {$contribution} ({$existing}, {$id})";

                return false;
            }
            $owners[$kind][$contribution] = $id;

            return $existing === null;
        };
        $lists = array_fill_keys(['sections', 'spaces', 'commands', 'rebuilders', 'healthChecks', 'pruners', 'purgeMembers', 'outboxConsumers', 'messageContributors', 'routes'], []);
        $listKinds = ['config' => 'sections', 'spaces' => 'spaces', 'commands' => 'commands', 'rebuilders' => 'rebuilders', 'healthChecks' => 'healthChecks', 'pruners' => 'pruners', 'purgeMembers' => 'purgeMembers', 'outboxConsumers' => 'outboxConsumers', 'messageContributors' => 'messageContributors', 'routes' => 'routes'];
        $unique = ['config' => 'config section', 'commands' => 'command'];
        $schema = self::CORE_SCHEMA_COMPONENTS;
        $stages = $stageOwners = $operations = $operationOwners = $channelTypes = $capabilities = [];
        $drivers = $driverDefaults = $spaceEntities = $models = $eventFamilies = $telemetry = $packages = $databases = [];

        foreach ($order as $id) {
            $node = $enabled[$id];
            $declarations = $node['declarations'];

            if (! $node['legacy']) {
                $packages[$id] = $node['manifest']->package;
                $databases[$id] = $node['manifest']->databases;
            }

            foreach ($listKinds as $kind => $field) {
                foreach ($declarations[$kind] ?? [] as $value) {
                    if (! is_string($value) || in_array($value, $lists[$field], true) && ! isset($unique[$kind])) {
                        continue;
                    }

                    if (isset($unique[$kind]) && ! $claim($unique[$kind], $value, $id)) {
                        continue;
                    }
                    $lists[$field][] = $value;
                }
            }

            foreach ($declarations['schema'] ?? [] as $component) {
                if (is_string($component) && $claim('schema component', $component, $id) && ! in_array($component, $schema, true)) {
                    $schema[] = $component;
                }
            }

            foreach ($declarations['stages'] ?? [] as $stage) {
                if ($stage instanceof StageDefinition) {
                    $claim('stage', $stage->id, $id);
                    $stages[] = $stage;
                    $stageOwners[$stage->id] ??= $id;
                }
            }

            foreach ($declarations['operations'] ?? [] as $operation) {
                if ($operation instanceof OperationDefinition && $claim('operation', $operation->id, $id)) {
                    $operations[] = $operation;
                    $operationOwners[$operation->id] = $id;
                }
            }

            foreach ($declarations['channelTypes'] ?? [] as [$type, $definition]) {
                if ($definition instanceof ChannelTypeDefinition && $claim('channel type', (string) $type, $id)) {
                    $channelTypes[(string) $type] = $definition;
                }
            }

            foreach ($declarations['capabilities'] ?? [] as $capability) {
                if ($capability instanceof CapabilityDefinition && $claim('capability', $capability->id, $id)) {
                    $capabilities[] = $capability;
                }
            }

            foreach ($declarations['drivers'] ?? [] as [$type, $name, $factory, $default]) {
                if (! is_string($type) || ! is_string($name) || ! is_string($factory)) {
                    continue;
                }

                if ($claim('driver', "{$type}:{$name}", $id)) {
                    $drivers[$type][$name] = $factory;
                }

                if ($default === true && $claim('driver-default', $type, $id)) {
                    $driverDefaults[$type] = $name;
                }
            }

            foreach ($declarations['spaceEntities'] ?? [] as [$entity, $suffix, $model]) {
                if ($claim('space entity', (string) $entity, $id)) {
                    $spaceEntities[(string) $entity] = [(string) $suffix, $model];

                    if (! $node['legacy']) {
                        $models[(string) $entity] = $model;
                    }
                }
            }

            foreach ($declarations['eventFamilies'] ?? [] as $family) {
                if ($family instanceof EventFamily && $claim('event family', $family->family, $id)) {
                    $eventFamilies[] = $family;
                }
            }

            foreach ($declarations['telemetryLabels'] ?? [] as [$label, $values]) {
                $telemetry[(string) $label] = array_values(array_unique([...($telemetry[(string) $label] ?? []), ...$values]));
            }
        }

        ksort($channelTypes, SORT_STRING);
        ksort($drivers, SORT_STRING);
        ksort($driverDefaults, SORT_STRING);
        ksort($telemetry, SORT_STRING);

        return new CompiledPluginGraph(
            key: $key,
            order: $order,
            packages: $packages,
            databases: $databases,
            disabled: $disabled,
            sections: $lists['sections'],
            schemaComponents: $schema,
            stages: $stages,
            stageOwners: $stageOwners,
            operations: $operations,
            operationOwners: $operationOwners,
            channelTypes: $channelTypes,
            spaces: $lists['spaces'],
            capabilities: $capabilities,
            drivers: $drivers,
            driverDefaults: $driverDefaults,
            routes: $lists['routes'],
            commands: $lists['commands'],
            rebuilders: $lists['rebuilders'],
            healthChecks: $lists['healthChecks'],
            pruners: $lists['pruners'],
            purgeMembers: $lists['purgeMembers'],
            outboxConsumers: $lists['outboxConsumers'],
            messageContributors: $lists['messageContributors'],
            spaceEntities: $spaceEntities,
            models: $models,
            eventFamilies: $eventFamilies,
            telemetryLabels: $telemetry,
        );
    }
}
