<?php

declare(strict_types=1);

namespace Chatom\Plugins\Internal;

use Chatom\Agents\Contracts\AgentHandler;
use Chatom\Agents\Contracts\TriggerPolicy;
use Chatom\Attributes\Spi;
use Chatom\Capabilities\Contracts\CapabilityEvaluator;
use Chatom\Capabilities\Enums\Capability;
use Chatom\Channels\Contracts\GrantableAction;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Configuration\Internal\Services\ConfigurationCompiler;
use Chatom\Diagnostics\Contracts\HealthCheck;
use Chatom\Documents\Contracts\ExtensionHandler;
use Chatom\Documents\Contracts\NodeCodec;
use Chatom\Documents\Contracts\NodeUpgrader;
use Chatom\Documents\Internal\LinkCardCodec;
use Chatom\Documents\NodeDefinition;
use Chatom\Events\EventFamilyRegistry;
use Chatom\Messages\Contracts\MessageContributor;
use Chatom\Messages\Contracts\MessagePurgeMember;
use Chatom\Operations\Contracts\ReceiptPolicy;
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
use Chatom\Storage\Contracts\MediaProbe;
use Chatom\Storage\Contracts\MessageFileSource;
use Chatom\Storage\Enums\MediaKind;
use Composer\InstalledVersions;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use ReflectionClass;
use ReflectionEnum;

/**
 * Compiles the registered plugins into one CompiledPluginGraph:
 *
 *   1. instantiate each class with `new $class()` and collect manifest + registrar declarations;
 *   2. validate ids, disabled ids, requires/optional edges, namespaces and contribution keys — every problem
 *      of every plugin is reported in one InvalidPluginGraphException, sorted;
 *   3. order the enabled plugins topologically (requires ∪ present optional), ties broken by id;
 *   4. merge their contributions in that order.
 *
 * No container or config access; checks schema files in installed package roots.
 * The registration order never matters.
 *
 * @phpstan-import-type Declarations from PluginRegistrar
 */
final class PluginGraphCompiler
{
    /** @var list<string> */
    public const array DRIVER_TYPES = ['storage', 'push', 'search', 'presence', 'broadcast'];

    /** Core contributions compiled into every graph; not a plugin. @var list<class-string<SchemaComponent>> */
    public const array CORE_SCHEMA_COMPONENTS = [CoreSchemaComponent::class, AuditSchemaComponent::class];

    /** `vendor.kind`, the slug of a document node. */
    private const string NODE_SLUG = '/^[a-z0-9]+(?:-[a-z0-9]+)*\.[a-z0-9]+(?:-[a-z0-9]+)*$/';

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
        'messageFiles' => MessageFileSource::class,
        'channelActions' => GrantableAction::class,
    ];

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
     * Edges of the enabled plugins: requires (must be registered and enabled) ∪ optional present and enabled.
     *
     * @param  array<string, array{class: string, manifest: PluginManifest, declarations: Declarations}>  $nodes
     * @param  array<string, array{class: string, manifest: PluginManifest, declarations: Declarations}>  $enabled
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

    /** @param  array{class: string, manifest: PluginManifest, declarations: Declarations}  $node */
    private function checkContributions(string $id, array $node): void
    {
        $declarations = $node['declarations'];

        foreach (self::CLASS_KINDS as $kind => $parent) {
            foreach ($declarations[$kind] ?? [] as $class) {
                $this->checkClass($id, $node, $kind, $class, $parent);
            }
        }

        foreach ($declarations['stages'] ?? [] as $stage) {
            if ($stage->handler !== null) {
                $this->checkNamespace($id, $node, 'stage', $stage->handler);
            }
        }

        foreach ($declarations['operations'] ?? [] as $operation) {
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

        $agents = [];
        foreach ($declarations['agents'] ?? [] as $definition) {
            if (isset($agents[$definition->actorType])) {
                $this->problems[] = "PLUGIN_DUPLICATE_CONTRIBUTION agent {$definition->actorType} ({$id}, {$id})";
            }
            $agents[$definition->actorType] = true;

            if (preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $definition->actorType) !== 1 || $definition->maxDepth < 1 || $definition->maxDepth > 100) {
                $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} agent type or maxDepth";
            }
            foreach ($definition->allowedAgentOrigins as $origin) {
                if (preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $origin) !== 1) {
                    $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} agent origin allowlist";
                }
            }
            $this->checkClass($id, $node, 'agent handler', $definition->handler, AgentHandler::class);
            $this->checkClass($id, $node, 'agent trigger', $definition->trigger, TriggerPolicy::class);
            foreach ([$definition->handler, $definition->trigger] as $class) {
                if (! class_exists($class) || ! new ReflectionClass($class)->isInstantiable()) {
                    $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} agent {$class} must be concrete";
                }
            }
        }

        $slugs = [];
        foreach ($declarations['nodes'] ?? [] as $definition) {
            if (isset($slugs[$definition->slug])) {
                $this->problems[] = "PLUGIN_DUPLICATE_CONTRIBUTION node {$definition->slug} ({$id}, {$id})";
            }
            $slugs[$definition->slug] = true;
            $this->checkNode($id, $node, $definition);
        }

        foreach ($declarations['capabilities'] ?? [] as $capability) {
            if (preg_match('/^[a-z][a-z0-9_]*$/', $capability->id) !== 1) {
                $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} capability";

                continue;
            }

            if ($capability->evaluator !== null) {
                $this->checkClass($id, $node, 'capability', $capability->evaluator, CapabilityEvaluator::class);
            }
        }

        foreach ($declarations['drivers'] ?? [] as [$type, $name, $factory]) {
            if (! in_array($type, self::DRIVER_TYPES, true) || preg_match('/^[a-z][a-z0-9_-]*$/', $name) !== 1) {
                $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} driver {$type}:{$name}";

                continue;
            }
            $this->checkClass($id, $node, 'driver', $factory, DriverFactory::class);
        }

        foreach ($declarations['spaceEntities'] ?? [] as [, , $model]) {
            $this->checkClass($id, $node, 'spaceEntity', $model, Model::class);
        }

        foreach ($declarations['models'] ?? [] as [$key, $model]) {
            if (preg_match('/^[a-z][a-z0-9_]*$/', $key) !== 1) {
                $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} model {$key}";

                continue;
            }
            $this->checkClass($id, $node, 'model', $model, Model::class);
        }

        foreach ($declarations['routes'] ?? [] as $file) {
            if (preg_match('#^(?:/|[A-Za-z]:[\\\\/]|\\\\\\\\)#', $file) !== 1 || ! is_file($file)) {
                $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} routes ".$file.' is not an absolute path to a file';
            }
        }

        foreach ($declarations['channelTypes'] ?? [] as [$key]) {
            if (preg_match('/^[a-z][a-z0-9_]*$/', $key) !== 1) {
                $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} channelType {$key}";
            }
        }

        foreach ($declarations['eventFamilies'] ?? [] as $family) {
            if ($family->owner !== $id || preg_match('/^'.preg_quote($id, '/').'\.[a-z][a-z0-9_-]*(?:\.[a-z][a-z0-9_-]*)*$/', $family->wireKey) !== 1 || $family->schema !== $family->wireKey || $family->schemaVersion < 1) {
                $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} eventFamily must use its owner, prefix and wire-key schema filename";

                continue;
            }
            $package = $node['manifest']->package;
            $path = InstalledVersions::isInstalled($package) ? InstalledVersions::getInstallPath($package) : null;
            $file = $path === null ? null : $path.'/resources/contracts/events/'.$family->schema.'.json';

            if ($file === null || ! is_file($file)) {
                $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} eventFamily schema is missing from {$package}";
            }
        }
    }

    /**
     * One node definition: slug and version, codec, upgrade chain (NODE_UPGRADE_CHAIN), child state
     * (NODE_CHILD_STATE) and handler (NODE_HANDLER).
     *
     * @param  array{class: string, manifest: PluginManifest, declarations: Declarations}  $node
     */
    private function checkNode(string $id, array $node, NodeDefinition $definition): void
    {
        $slug = $definition->slug;

        if (preg_match(self::NODE_SLUG, $slug) !== 1) {
            $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} node {$slug} slug must be a lowercase vendor.kind";
        }

        if ($definition->version < 1) {
            $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} node {$slug} version must be at least 1";
        }

        if ($definition->codec !== null) {
            $this->checkNodeClass($id, $node, 'PLUGIN_INVALID_CONTRIBUTION', "node {$slug} codec", 'node codec', $definition->codec, NodeCodec::class, instantiable: true);
        }
        $this->checkUpgraders($id, $node, $definition);
        $this->checkChildState($id, $node, $definition);

        if ($definition->handler !== null) {
            $this->checkNodeClass($id, $node, 'NODE_HANDLER', "node {$slug} handler", 'node handler', $definition->handler, ExtensionHandler::class, instantiable: false);
        }
    }

    /**
     * A node's codec, upgrader or handler: a class of the required type inside the plugin namespace, and — for codecs
     * and upgraders, which are created with `new` — instantiable without arguments. Takes mixed because a plugin may
     * pass anything at runtime. Returns whether the class is usable.
     *
     * @param  array{class: string, manifest: PluginManifest, declarations: Declarations}  $node
     * @param  class-string  $parent
     */
    private function checkNodeClass(string $id, array $node, string $code, string $label, string $kind, mixed $class, string $parent, bool $instantiable): bool
    {
        if (! is_string($class) || ! is_a($class, $parent, true)) {
            $this->problems[] = "{$code} {$id} {$label} ".(is_string($class) ? $class : get_debug_type($class))." is not a {$parent}";

            return false;
        }
        $this->checkNamespace($id, $node, $kind, $class);

        if ($instantiable && ! $this->instantiable($class)) {
            $this->problems[] = "{$code} {$id} {$label} {$class} must be instantiable without arguments";

            return false;
        }

        return true;
    }

    /**
     * NODE_UPGRADE_CHAIN: the upgraders cover exactly 1 … version-1, one step each, in order.
     *
     * @param  array{class: string, manifest: PluginManifest, declarations: Declarations}  $node
     */
    private function checkUpgraders(string $id, array $node, NodeDefinition $definition): void
    {
        $slug = $definition->slug;
        $steps = max(0, $definition->version - 1);

        if (count($definition->upgraders) !== $steps) {
            $this->problems[] = "NODE_UPGRADE_CHAIN {$id} node {$slug} version {$definition->version} needs {$steps} upgraders (one per past version), got ".count($definition->upgraders);
        }

        foreach ($definition->upgraders as $index => $upgrader) {
            if (! $this->checkNodeClass($id, $node, 'NODE_UPGRADE_CHAIN', "node {$slug} upgrader", 'node upgrader', $upgrader, NodeUpgrader::class, instantiable: true)) {
                continue;
            }
            $from = (new $upgrader)->from();

            if ($from !== $index + 1) {
                $this->problems[] = "NODE_UPGRADE_CHAIN {$id} node {$slug} upgrader {$upgrader} at position ".($index + 1)." upgrades from version {$from}, expected ".($index + 1);
            }
        }
    }

    /**
     * NODE_CHILD_STATE: child state needs a typed model and the id of a schema component of the same plugin (assertNodeSchemas()
     * proves the id exists once the components are built) and stays at version 1, because an upgrade chain rewrites the
     * node data only, never the child rows; no other storage may declare either.
     *
     * @param  array{class: string, manifest: PluginManifest, declarations: Declarations}  $node
     */
    private function checkChildState(string $id, array $node, NodeDefinition $definition): void
    {
        $slug = $definition->slug;

        if (! $definition->usesChildState()) {
            if ($definition->stateModel !== null || $definition->schemaComponent !== null) {
                $this->problems[] = "NODE_CHILD_STATE {$id} node {$slug} storage {$definition->storage->value} must not declare a stateModel or schemaComponent";
            }

            return;
        }

        if ($definition->version > 1 || $definition->upgraders !== []) {
            $this->problems[] = "NODE_CHILD_STATE {$id} node {$slug} child_state storage must stay at version 1 without upgraders: stored child rows are not upgraded";
        }

        if ($definition->stateModel === null || ! is_a($definition->stateModel, Model::class, true)) {
            $this->problems[] = "NODE_CHILD_STATE {$id} node {$slug} child_state storage requires a stateModel that is an Eloquent model";
        } else {
            $this->checkNamespace($id, $node, 'node state model', $definition->stateModel);
        }

        if ($definition->schemaComponent === null || preg_match('/^[a-z][a-z0-9_]{0,23}$/', $definition->schemaComponent) !== 1) {
            $this->problems[] = "NODE_CHILD_STATE {$id} node {$slug} child_state storage requires the schemaComponent id of a schema component of the same plugin";
        }
    }

    private function instantiable(string $class): bool
    {
        if (! class_exists($class)) {
            return false;
        }
        $reflection = new ReflectionClass($class);

        return $reflection->isInstantiable() && ($reflection->getConstructor()?->getNumberOfRequiredParameters() ?? 0) === 0;
    }

    /** @param  array{class: string, manifest: PluginManifest, declarations: Declarations}  $node */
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
     * A contributed class lives under the plugin's namespace root (its first two segments) or is a core
     * #[Spi] class.
     *
     * @param  array{class: string, manifest: PluginManifest, declarations: Declarations}  $node
     */
    private function checkNamespace(string $id, array $node, string $kind, string $class): void
    {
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
     * @param  array<string, array{class: string, manifest: PluginManifest, declarations: Declarations}>  $enabled
     * @param  list<string>  $disabled
     */
    private function merge(string $key, array $order, array $enabled, array $disabled): CompiledPluginGraph
    {
        $owners = [];
        foreach (EventFamilyRegistry::withDefaults()->all() as $family) {
            $owners['event family'][$family->family] = 'core';
            $owners['event wire key'][$family->wireKey] = 'core';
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
        /** @var array<string, list<class-string>> $lists */
        $lists = array_fill_keys(['sections', 'spaces', 'commands', 'rebuilders', 'healthChecks', 'pruners', 'purgeMembers', 'outboxConsumers', 'messageContributors'], []);
        $routes = [];
        $listKinds = ['config' => 'sections', 'spaces' => 'spaces', 'commands' => 'commands', 'rebuilders' => 'rebuilders', 'healthChecks' => 'healthChecks', 'pruners' => 'pruners', 'purgeMembers' => 'purgeMembers', 'outboxConsumers' => 'outboxConsumers', 'messageContributors' => 'messageContributors'];
        $unique = ['config' => 'config section', 'commands' => 'command'];
        $schema = self::CORE_SCHEMA_COMPONENTS;
        $stages = $stageOwners = $operations = $operationOwners = $channelTypes = $channelActions = $capabilities = [];
        foreach (ChannelAction::cases() as $core) {
            $owners['channel action'][$core->value] = 'core';
        }
        $nodes = $nodeOwners = $schemaOwners = $agents = [];
        foreach (self::coreNodes() as $core) {
            $owners['node'][$core->slug] = 'core';
            $nodes[$core->slug] = $core;
            $nodeOwners[$core->slug] = 'core';
        }
        $drivers = $driverDefaults = $spaceEntities = $models = $eventFamilies = $telemetry = $packages = $databases = [];
        $messageFiles = null;
        $mediaProbes = $ownMediaProbes = $ownMessageFiles = [];

        foreach ($order as $id) {
            $node = $enabled[$id];
            $declarations = $node['declarations'];

            $packages[$id] = $node['manifest']->package;
            $databases[$id] = $node['manifest']->databases;

            foreach ($listKinds as $kind => $field) {
                foreach ($declarations[$kind] ?? [] as $value) {
                    if (in_array($value, $lists[$field], true) && ! isset($unique[$kind])) {
                        continue;
                    }

                    if (isset($unique[$kind]) && ! $claim($unique[$kind], $value, $id)) {
                        continue;
                    }

                    if (class_exists($value)) {
                        $lists[$field][] = $value;
                    }
                }
            }

            foreach ($declarations['mediaProbes'] ?? [] as [$kind, $probe]) {
                if (MediaKind::tryFrom($kind) === null || ! is_subclass_of($probe, MediaProbe::class)) {
                    $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} media probe {$kind}";

                    continue;
                }

                // One probe per kind: a second claim, also from the same plugin, is a compile error; the last never wins.
                if (isset($ownMediaProbes[$id][$kind])) {
                    $this->problems[] = "PLUGIN_DUPLICATE_CONTRIBUTION media probe {$kind} ({$id}, {$id})";

                    continue;
                }
                $ownMediaProbes[$id][$kind] = true;

                if ($claim('media probe', $kind, $id)) {
                    $mediaProbes[$kind] = $probe;
                }
            }

            foreach ($declarations['messageFiles'] ?? [] as $source) {
                // One provider of message files: a second claim, also from the same plugin, is a compile error.
                if (isset($ownMessageFiles[$id])) {
                    $this->problems[] = "PLUGIN_DUPLICATE_CONTRIBUTION message file provider ({$id}, {$id})";

                    continue;
                }
                $ownMessageFiles[$id] = true;

                if ($claim('message file provider', 'message-files', $id) && class_exists($source)) {
                    $messageFiles = $source;
                }
            }

            foreach ($declarations['routes'] ?? [] as $route) {
                if (! in_array($route, $routes, true)) {
                    $routes[] = $route;
                }
            }

            foreach ($declarations['schema'] ?? [] as $component) {
                if ($claim('schema component', $component, $id) && ! in_array($component, $schema, true) && class_exists($component)) {
                    $schema[] = $component;
                    $schemaOwners[$component] = $id;
                }
            }

            foreach ($declarations['stages'] ?? [] as $stage) {
                $claim('stage', $stage->id, $id);
                $stages[] = $stage;
                $stageOwners[$stage->id] ??= $id;
            }

            foreach ($declarations['operations'] ?? [] as $operation) {
                if ($claim('operation', $operation->id, $id)) {
                    $operations[] = $operation;
                    $operationOwners[$operation->id] = $id;
                }
            }

            foreach ($declarations['channelTypes'] ?? [] as [$type, $definition]) {
                if ($claim('channel type', $type, $id)) {
                    $channelTypes[$type] = $definition;
                }
            }

            foreach ($declarations['channelActions'] ?? [] as $enum) {
                // checkClass() has already reported a class that is not a GrantableAction enum.
                if (! enum_exists($enum)) {
                    continue;
                }

                if ((string) new ReflectionEnum($enum)->getBackingType() !== 'string') {
                    $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} channelActions {$enum} must be string-backed";

                    continue;
                }

                foreach ($enum::cases() as $action) {
                    if ($claim('channel action', $action->value, $id)) {
                        $channelActions[$action->value] = $id;
                    }
                }
            }

            foreach ($declarations['capabilities'] ?? [] as $capability) {
                if ($claim('capability', $capability->id, $id)) {
                    $capabilities[] = $capability;
                }
            }

            foreach ($declarations['drivers'] ?? [] as [$type, $name, $factory, $default]) {
                if ($claim('driver', "{$type}:{$name}", $id) && class_exists($factory)) {
                    $drivers[$type][$name] = $factory;
                }

                if ($default === true && $claim('driver-default', $type, $id)) {
                    $driverDefaults[$type] = $name;
                }
            }

            foreach ($declarations['spaceEntities'] ?? [] as [$entity, $suffix, $model]) {
                if ($claim('space entity', $entity, $id)) {
                    $spaceEntities[$entity] = [$suffix, $model];

                    $models[$entity] = $model;
                }
            }

            foreach ($declarations['models'] ?? [] as [$entity, $model]) {
                if ($claim('model', $entity, $id)) {
                    $models[$entity] = $model;
                }
            }

            foreach ($declarations['agents'] ?? [] as $definition) {
                if ($claim('agent', $definition->actorType, $id)) {
                    $agents[$definition->actorType] = $definition;
                }
            }

            foreach ($declarations['nodes'] ?? [] as $definition) {
                if ($claim('node', $definition->slug, $id)) {
                    $nodes[$definition->slug] = $definition;
                    $nodeOwners[$definition->slug] = $id;
                }
            }

            foreach ($declarations['eventFamilies'] ?? [] as $family) {
                if ($claim('event family', $family->family, $id)) {
                    $claim('event wire key', $family->wireKey, $id);
                    $eventFamilies[] = $family;
                }
            }

            foreach ($declarations['telemetryLabels'] ?? [] as [$label, $values]) {
                $telemetry[$label] = array_values(array_unique([...($telemetry[$label] ?? []), ...$values]));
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
            sections: array_values(array_filter($lists['sections'], static fn (string $class): bool => is_a($class, ConfigSection::class, true))),
            schemaComponents: $schema,
            stages: $stages,
            stageOwners: $stageOwners,
            operations: $operations,
            operationOwners: $operationOwners,
            channelTypes: $channelTypes,
            channelActions: $channelActions,
            spaces: array_values(array_filter($lists['spaces'], static fn (string $class): bool => is_a($class, ChatSpaceProvider::class, true))),
            capabilities: $capabilities,
            drivers: $drivers,
            driverDefaults: $driverDefaults,
            routes: $routes,
            commands: $lists['commands'],
            rebuilders: $lists['rebuilders'],
            healthChecks: $lists['healthChecks'],
            pruners: $lists['pruners'],
            purgeMembers: $lists['purgeMembers'],
            outboxConsumers: $lists['outboxConsumers'],
            messageContributors: $lists['messageContributors'],
            messageFiles: $messageFiles,
            mediaProbes: $mediaProbes,
            spaceEntities: $spaceEntities,
            models: $models,
            eventFamilies: $eventFamilies,
            telemetryLabels: $telemetry,
            nodes: $nodes,
            nodeOwners: $nodeOwners,
            schemaOwners: $schemaOwners,
            agents: $agents,
        );
    }
}
