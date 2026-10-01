<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal;

use Chatom\Capabilities\Enums\Capability;
use Chatom\Capabilities\Internal\CapabilityRegistry;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Data\ResolvedExtension;
use Chatom\Documents\ExtensionRegistry;
use Chatom\Messages\Models\Message;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Spaces\Internal\SpaceRegistry;
use Illuminate\Database\Eloquent\Model;

/**
 * Read-only evaluator that builds the unified resolved nodes[] companion for
 * the read surface (Part A4). It walks each message's `content` document, and for
 * every `extension` node produces a ResolvedExtension keyed by the node's
 * instanceId: a render-only node passes its own attrs.data through, while a
 * stateful (storage:child_table) node has the kind's child-row `data` MERGED on
 * top of the node snapshot.
 *
 * It is a Service-layer evaluator: it persists nothing and accepts no Request.
 *
 * N+1 avoidance: resolveMany() collects the stateful instanceIds across ALL the
 * visible messages, then loads the child rows in ONE query per child-model class
 * (a whereIn over message_id, space-scoped), and groups them by
 * (message_id, instance_id) in memory — so a 50-message history page costs one
 * extra query per stateful kind, not one per node.
 */
final readonly class MessageExtensionResolver
{
    public function __construct(
        private ExtensionRegistry $nodes,
        private CapabilityRegistry $capabilities,
    ) {}

    /**
     * Resolve the nodes[] for a single message (a one-message batch).
     *
     * @return array<int, ResolvedExtension>
     */
    public function resolve(Message $message, ?string $space = null): array
    {
        return $this->resolveMany(messages: [$message], space: $space)[$this->key($message)] ?? [];
    }

    /**
     * Resolve the nodes[] for many messages at once, batch-loading every
     * stateful kind's child rows to avoid N+1.
     *
     * @param  iterable<int, Message>  $messages
     * @return array<string, array<int, ResolvedExtension>> message key => resolved nodes
     */
    public function resolveMany(iterable $messages, ?string $space = null): array
    {
        $messages = $this->index(messages: $messages);

        if ($messages === []) {
            return [];
        }

        $state = $this->loadChildState(messages: $messages, space: $space);

        $resolved = [];

        foreach ($messages as $key => $message) {
            $resolved[$key] = $this->resolveOne(message: $message, key: $key, state: $state);
        }

        return $resolved;
    }

    /**
     * @param  array<string, array<string, array<string, mixed>>>  $state  childModel => "{messageKey}\0{instanceId}" => data
     * @return array<int, ResolvedExtension>
     */
    private function resolveOne(Message $message, string $key, array $state): array
    {
        $document = $this->document(message: $message);

        if (! $document instanceof MessageDocument) {
            return [];
        }

        $resolved = [];

        foreach ($document->extensionNodes() as $attrs) {
            $entry = $this->resolveNode(attrs: $attrs, messageKey: $key, state: $state);

            if ($entry instanceof ResolvedExtension) {
                $resolved[] = $entry;
            }
        }

        return $resolved;
    }

    /**
     * @param  array<string, mixed>  $attrs
     * @param  array<string, array<string, array<string, mixed>>>  $state
     */
    private function resolveNode(array $attrs, string $messageKey, array $state): ?ResolvedExtension
    {
        $slug = $attrs['ext'] ?? null;

        if (! is_string($slug) || $slug === '') {
            return null;
        }

        $instanceId = $attrs['instanceId'] ?? null;

        if (! is_string($instanceId) || $instanceId === '') {
            return null;
        }

        $nodeData = is_array($attrs['data'] ?? null) ? $attrs['data'] : [];
        $version = is_int($attrs['version'] ?? null) ? $attrs['version'] : 1;
        $fallback = is_string($attrs['fallbackText'] ?? null) ? $attrs['fallbackText'] : null;

        $data = $this->mergeChildState(
            slug: $slug,
            nodeData: $nodeData,
            messageKey: $messageKey,
            instanceId: $instanceId,
            state: $state,
        );

        return new ResolvedExtension(
            type: $slug,
            version: $version,
            instanceId: $instanceId,
            fallbackText: $fallback,
            data: $data,
        );
    }

    /**
     * Merge the stateful child-row `data` over the node snapshot for a child_table
     * kind; a render-only kind keeps its node data unchanged.
     *
     * @param  array<string, mixed>  $nodeData
     * @param  array<string, array<string, array<string, mixed>>>  $state
     * @return array<string, mixed>
     */
    private function mergeChildState(string $slug, array $nodeData, string $messageKey, string $instanceId, array $state): array
    {
        if (! $this->nodes->has($slug)) {
            return $nodeData;
        }

        $definition = $this->nodes->get($slug);

        if (! $definition->usesChildTable() || $definition->model === null) {
            return $nodeData;
        }

        $rowData = $state[$definition->model][$this->stateKey(messageKey: $messageKey, instanceId: $instanceId)] ?? null;

        if (! is_array($rowData)) {
            return $nodeData;
        }

        return [...$nodeData, ...$rowData];
    }

    /**
     * Load every stateful kind's child rows for the visible messages in one query
     * per child-model class, returning their `data` indexed by child model and a
     * (messageKey, instanceId) composite.
     *
     * @param  array<string, Message>  $messages
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function loadChildState(array $messages, ?string $space): array
    {
        $messageIds = $this->messageIdMap(messages: $messages);

        if ($messageIds === []) {
            return [];
        }

        if (! $this->capabilities->forSpace($space)->allowsRead(Capability::ExtensionChildStorage)) {
            return [];
        }

        $state = [];

        foreach ($this->statefulModels() as $modelClass) {
            $state[$modelClass] = $this->loadRowsFor(
                modelClass: $modelClass,
                messageIds: array_keys($messageIds),
                idToKey: $messageIds,
                space: $space,
            );
        }

        return $state;
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @param  array<int, string>  $messageIds
     * @param  array<string, string>  $idToKey  message id => message key
     * @return array<string, array<string, mixed>> "{messageKey}\0{instanceId}" => data
     */
    private function loadRowsFor(string $modelClass, array $messageIds, array $idToKey, ?string $space): array
    {
        $query = (method_exists($modelClass, 'forSpace') ? $modelClass::forSpace(app(CompiledSchema::class)->space(app(SpaceRegistry::class)->get($space ?? 'default')->aliasOfId() ?? $space ?? 'default')) : new $modelClass)->newQuery()->whereIn('message_id', $messageIds);

        $rows = [];

        foreach ($query->get() as $row) {
            /** @var Model $row */
            $messageId = (string) $row->getAttribute('message_id');
            $instanceId = (string) $row->getAttribute('instance_id');
            $key = $idToKey[$messageId] ?? null;

            if ($key === null) {
                continue;
            }

            $data = $row->getAttribute('data');
            $rows[$this->stateKey(messageKey: $key, instanceId: $instanceId)] = is_array($data) ? $data : [];
        }

        return $rows;
    }

    /**
     * The distinct child-model classes of every registered stateful kind.
     *
     * @return array<int, class-string<Model>>
     */
    private function statefulModels(): array
    {
        $models = [];

        foreach ($this->nodes->all() as $definition) {
            if ($definition->usesChildTable() && $definition->model !== null) {
                /** @var class-string<Model> $model */
                $model = $definition->model;
                $models[$model] = $model;
            }
        }

        return array_values($models);
    }

    /**
     * Map message id => message key for the visible messages (the whereIn source
     * and the regrouping lookup).
     *
     * @param  array<string, Message>  $messages
     * @return array<string, string>
     */
    private function messageIdMap(array $messages): array
    {
        $map = [];

        foreach ($messages as $key => $message) {
            $map[(string) $message->getKey()] = $key;
        }

        return $map;
    }

    /**
     * @param  iterable<int, Message>  $messages
     * @return array<string, Message>
     */
    private function index(iterable $messages): array
    {
        $indexed = [];

        foreach ($messages as $message) {
            $indexed[$this->key($message)] = $message;
        }

        return $indexed;
    }

    private function document(Message $message): ?MessageDocument
    {
        $content = $message->getAttribute('content');

        if (! is_array($content)) {
            return null;
        }

        return MessageDocument::fromArray($content);
    }

    private function key(Message $message): string
    {
        return (string) $message->getKey();
    }

    private function stateKey(string $messageKey, string $instanceId): string
    {
        return $messageKey."\0".$instanceId;
    }
}
