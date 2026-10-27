<?php

declare(strict_types=1);

namespace Chatom\Plugins\Internal\Compilation;

use Chatom\Agents\Contracts\DurableAgentHandler;
use Chatom\Agents\Contracts\TriggerPolicy;
use Chatom\Agents\Data\AgentDefinition;
use Chatom\Agents\Internal\Compatibility\LegacyHostAgentAdapter;
use Chatom\Documents\Contracts\ExtensionHandlerV2;
use Chatom\Documents\Contracts\NodeCodec;
use Chatom\Documents\Contracts\NodeStateStore;
use Chatom\Documents\Contracts\NodeUpgrader;
use Chatom\Documents\Internal\Compatibility\FirstPartyOwners;
use Chatom\Documents\Internal\Compatibility\LegacyHostExtensionAdapter;
use Chatom\Documents\NodeDefinition;
use Chatom\Messages\Contracts\MessageContributor;
use Chatom\Messages\Contracts\MessageViewContributor;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Plugins\Internal\PluginGraphCompiler;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Storage\Contracts\MediaProbe;
use Chatom\Storage\Contracts\MessageFileSource;
use Chatom\Storage\Enums\MediaKind;
use Illuminate\Database\Eloquent\Model;
use ReflectionClass;

/** @phpstan-import-type Declarations from PluginRegistrar */
final readonly class ContentCompiler
{
    public function __construct(private ContributionChecks $checks) {}

    /**
     * @param  array<string, array{class: string, manifest: PluginManifest, declarations: Declarations}>  $enabled
     * @return array{messageContributors: list<class-string>, messageFiles: class-string<MessageFileSource>|null, mediaProbes: array<string, class-string<MediaProbe>>, spaceEntities: array<string, array{0: string, 1: class-string<Model>}>, models: array<string, class-string<Model>>, agents: array<string, AgentDefinition>, nodes: array<string, NodeDefinition>, nodeOwners: array<string, string>}
     */
    public function compile(array $enabled): array
    {
        foreach ($enabled as $id => $node) {
            $declarations = $node['declarations'];

            foreach ($declarations['messageContributors'] ?? [] as $class) {
                $this->checks->checkClass($id, $node, 'messageContributors', $class,
                    is_a($class, MessageViewContributor::class, true) ? MessageViewContributor::class : MessageContributor::class);
            }

            foreach ($declarations['messageFiles'] ?? [] as $class) {
                $this->checks->checkClass($id, $node, 'messageFiles', $class, MessageFileSource::class);
            }

            $agents = [];
            foreach ($declarations['agents'] ?? [] as $definition) {
                if (isset($agents[$definition->actorType])) {
                    $this->checks->problems[] = "PLUGIN_DUPLICATE_CONTRIBUTION agent {$definition->actorType} ({$id}, {$id})";
                }
                $agents[$definition->actorType] = true;

                if (preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $definition->actorType) !== 1 || $definition->maxDepth < 1 || $definition->maxDepth > 100) {
                    $this->checks->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} agent type or maxDepth";
                }
                foreach ($definition->allowedAgentOrigins as $origin) {
                    if (preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $origin) !== 1) {
                        $this->checks->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} agent origin allowlist";
                    }
                }

                if ($definition->durable) {
                    if (! is_a($definition->handler, DurableAgentHandler::class, true)) {
                        $this->checks->problems[] = "DURABLE_AGENT_HANDLER_REQUIRED {$id} {$definition->actorType}";
                    }

                    if ($definition->handlerKey === null || $definition->handlerKey === '' || strlen($definition->handlerKey) > 128 || preg_match('//u', $definition->handlerKey) !== 1
                        || ! self::validAgentVersions($definition->supportedVersions, $definition->version)) {
                        $this->checks->problems[] = "DURABLE_AGENT_DEFINITION_INVALID {$id} {$definition->actorType}";
                    }
                }
                $this->checks->checkClass($id, $node, 'agent handler', $definition->handler, $definition->durable ? DurableAgentHandler::class : LegacyHostAgentAdapter::contract());
                $this->checks->checkClass($id, $node, 'agent trigger', $definition->trigger, TriggerPolicy::class);
                foreach ([$definition->handler, $definition->trigger] as $class) {
                    if (! class_exists($class) || ! new ReflectionClass($class)->isInstantiable()) {
                        $this->checks->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} agent {$class} must be concrete";
                    }
                }
            }

            $slugs = [];
            foreach ($declarations['nodes'] ?? [] as $definition) {
                if (isset($slugs[$definition->slug])) {
                    $this->checks->problems[] = "PLUGIN_DUPLICATE_CONTRIBUTION node {$definition->slug} ({$id}, {$id})";
                }
                $slugs[$definition->slug] = true;
                $this->checkNode($id, $node, $definition);
            }

            foreach ($declarations['spaceEntities'] ?? [] as [, , $model]) {
                $this->checks->checkClass($id, $node, 'spaceEntity', $model, Model::class);
            }

            foreach ($declarations['models'] ?? [] as [$key, $model]) {
                if (preg_match('/^[a-z][a-z0-9_]*$/', $key) !== 1) {
                    $this->checks->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} model {$key}";

                    continue;
                }
                $this->checks->checkClass($id, $node, 'model', $model, Model::class);
            }
        }

        $messageContributors = [];
        $mediaProbes = [];
        $spaceEntities = [];
        $models = [];
        $agents = [];
        $nodes = [];
        $nodeOwners = [];
        $messageFiles = null;
        $ownMediaProbes = $ownMessageFiles = $contributorKeys = [];

        foreach (PluginGraphCompiler::coreNodes() as $core) {
            $this->checks->reserve('node', $core->slug);
            $nodes[$core->slug] = $core;
            $nodeOwners[$core->slug] = 'core';
        }

        foreach ($enabled as $id => $node) {
            $declarations = $node['declarations'];

            foreach ($declarations['messageContributors'] ?? [] as $value) {
                if (in_array($value, $messageContributors, true)) {
                    continue;
                }

                if (class_exists($value)) {
                    $messageContributors[] = $value;
                    $this->checkContributorKey($id, $value, $contributorKeys);
                }
            }

            foreach ($declarations['mediaProbes'] ?? [] as [$kind, $probe]) {
                if (MediaKind::tryFrom($kind) === null || ! is_subclass_of($probe, MediaProbe::class)) {
                    $this->checks->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} media probe {$kind}";

                    continue;
                }

                // One probe per kind: a second claim, also from the same plugin, is a compile error; the last never wins.
                if (isset($ownMediaProbes[$id][$kind])) {
                    $this->checks->problems[] = "PLUGIN_DUPLICATE_CONTRIBUTION media probe {$kind} ({$id}, {$id})";

                    continue;
                }
                $ownMediaProbes[$id][$kind] = true;

                if ($this->checks->claim('media probe', $kind, $id)) {
                    $mediaProbes[$kind] = $probe;
                }
            }

            foreach ($declarations['messageFiles'] ?? [] as $source) {
                // One provider of message files: a second claim, also from the same plugin, is a compile error.
                if (isset($ownMessageFiles[$id])) {
                    $this->checks->problems[] = "PLUGIN_DUPLICATE_CONTRIBUTION message file provider ({$id}, {$id})";

                    continue;
                }
                $ownMessageFiles[$id] = true;

                if ($this->checks->claim('message file provider', 'message-files', $id) && class_exists($source)) {
                    $messageFiles = $source;
                }
            }

            foreach ($declarations['spaceEntities'] ?? [] as [$entity, $suffix, $model]) {
                if ($this->checks->claim('space entity', $entity, $id)) {
                    $spaceEntities[$entity] = [$suffix, $model];

                    $models[$entity] = $model;
                }
            }

            foreach ($declarations['models'] ?? [] as [$entity, $model]) {
                if ($this->checks->claim('model', $entity, $id)) {
                    $models[$entity] = $model;
                }
            }

            foreach ($declarations['agents'] ?? [] as $definition) {
                if ($this->checks->claim('agent', $definition->actorType, $id)) {
                    $agents[$definition->actorType] = $definition;
                }
            }

            foreach ($declarations['nodes'] ?? [] as $definition) {
                if ($this->checks->claim('node', $definition->slug, $id)) {
                    $nodes[$definition->slug] = $definition;
                    $nodeOwners[$definition->slug] = $id;
                }
            }
        }

        return [
            'messageContributors' => $messageContributors,
            'messageFiles' => $messageFiles,
            'mediaProbes' => $mediaProbes,
            'spaceEntities' => $spaceEntities,
            'models' => $models,
            'agents' => $agents,
            'nodes' => $nodes,
            'nodeOwners' => $nodeOwners,
        ];
    }

    /** `vendor.kind`, the slug of a document node. */
    private const string NODE_SLUG = '/^[a-z0-9]+(?:-[a-z0-9]+)*\.[a-z0-9]+(?:-[a-z0-9]+)*$/';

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
            $this->checks->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} node {$slug} slug must be a lowercase vendor.kind";
        }

        if ($definition->version < 1) {
            $this->checks->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} node {$slug} version must be at least 1";
        }

        if ($definition->codec !== null) {
            $this->checkNodeClass($id, $node, 'PLUGIN_INVALID_CONTRIBUTION', "node {$slug} codec", 'node codec', $definition->codec, NodeCodec::class, instantiable: true);
        }
        $this->checkUpgraders($id, $node, $definition);
        $this->checkChildState($id, $node, $definition);

        if ($definition->handler !== null) {
            if ($definition->stateStore !== null && ! is_a($definition->handler, ExtensionHandlerV2::class, true)) {
                $this->checks->problems[] = "NODE_HANDLER {$id} node {$slug} owner store requires ExtensionHandlerV2";
            }
            $this->checkNodeClass($id, $node, 'NODE_HANDLER', "node {$slug} handler", 'node handler', $definition->handler,
                is_a($definition->handler, ExtensionHandlerV2::class, true) ? ExtensionHandlerV2::class : LegacyHostExtensionAdapter::contract(), instantiable: false);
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
            $this->checks->problems[] = "{$code} {$id} {$label} ".(is_string($class) ? $class : get_debug_type($class))." is not a {$parent}";

            return false;
        }
        $this->checks->checkNamespace($id, $node, $kind, $class);

        if ($instantiable && ! $this->checks->instantiable($class)) {
            $this->checks->problems[] = "{$code} {$id} {$label} {$class} must be instantiable without arguments";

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
            $this->checks->problems[] = "NODE_UPGRADE_CHAIN {$id} node {$slug} version {$definition->version} needs {$steps} upgraders (one per past version), got ".count($definition->upgraders);
        }

        foreach ($definition->upgraders as $index => $upgrader) {
            if (! $this->checkNodeClass($id, $node, 'NODE_UPGRADE_CHAIN', "node {$slug} upgrader", 'node upgrader', $upgrader, NodeUpgrader::class, instantiable: true)) {
                continue;
            }
            $from = (new $upgrader)->from();

            if ($from !== $index + 1) {
                $this->checks->problems[] = "NODE_UPGRADE_CHAIN {$id} node {$slug} upgrader {$upgrader} at position ".($index + 1)." upgrades from version {$from}, expected ".($index + 1);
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
            if ($definition->stateModel !== null || $definition->stateStore !== null || $definition->schemaComponent !== null) {
                $this->checks->problems[] = "NODE_CHILD_STATE {$id} node {$slug} storage {$definition->storage->value} must not declare a stateModel or schemaComponent";
            }

            return;
        }

        if ($definition->stateModel !== null && FirstPartyOwners::contains($id, $node['class'])) {
            $this->checks->problems[] = "NODE_LEGACY_FIRST_PARTY {$id} node {$slug} must use an owner NodeStateStore; legacy models are external-host only";
        }

        if ($definition->version > 1 || $definition->upgraders !== []) {
            $this->checks->problems[] = "NODE_CHILD_STATE {$id} node {$slug} child_state storage must stay at version 1 without upgraders: stored child rows are not upgraded";
        }

        if ($definition->stateStore !== null) {
            if ($definition->stateModel !== null) {
                $this->checks->problems[] = "NODE_CHILD_STATE {$id} node {$slug} requires exactly one stateStore or legacy stateModel";
            }
            $this->checkNodeClass($id, $node, 'NODE_CHILD_STATE', "node {$slug} store", 'node state store', $definition->stateStore, NodeStateStore::class, instantiable: false);
        } elseif ($definition->stateModel === null || ! is_a($definition->stateModel, Model::class, true)) {
            $this->checks->problems[] = "NODE_CHILD_STATE {$id} node {$slug} child_state storage requires a stateModel that is an Eloquent model";
        } else {
            $this->checks->checkNamespace($id, $node, 'node state model', $definition->stateModel);
        }

        if ($definition->schemaComponent === null || preg_match('/^[a-z][a-z0-9_]{0,23}$/', $definition->schemaComponent) !== 1) {
            $this->checks->problems[] = "NODE_CHILD_STATE {$id} node {$slug} child_state storage requires the schemaComponent id of a schema component of the same plugin";
        }
    }

    /**
     * The key of a message contributor is unique and never a core field name of the message wire. A contributor that
     * needs constructor arguments cannot be asked here: it is checked when it is first hydrated.
     *
     * @param  array<string, string>  $keys  key => plugin id
     */
    private function checkContributorKey(string $id, string $class, array &$keys): void
    {
        if (! $this->checks->instantiable($class) || (! is_a($class, MessageContributor::class, true) && ! is_a($class, MessageViewContributor::class, true))) {
            return;
        }
        $key = new $class()->key();

        if (in_array($key, PluginContributions::RESERVED_MESSAGE_FIELDS, true)) {
            $this->checks->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} message contributor {$class} key {$key} is a reserved core field";

            return;
        }

        if (isset($keys[$key])) {
            $this->checks->problems[] = "PLUGIN_DUPLICATE_CONTRIBUTION message contributor key {$key} ({$keys[$key]}, {$id})";

            return;
        }
        $keys[$key] = $id;
    }

    private static function validAgentVersions(mixed $versions, int $producer): bool
    {
        return $producer > 0 && is_array($versions) && array_is_list($versions)
            && in_array($producer, $versions, true) && count(array_unique($versions, SORT_REGULAR)) === count($versions)
            && ! array_any($versions, static fn ($v): bool => ! is_int($v) || $v < 1);
    }
}
