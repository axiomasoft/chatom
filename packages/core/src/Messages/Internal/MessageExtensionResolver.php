<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal;

use Chatom\Capabilities\Enums\Capability;
use Chatom\Capabilities\Internal\CapabilityRegistry;
use Chatom\Documents\Contracts\NodeStateStore;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Data\NodeStateReadBatch;
use Chatom\Documents\Data\NodeStateReference;
use Chatom\Documents\Data\NodeStateSnapshot;
use Chatom\Documents\Data\ResolvedExtension;
use Chatom\Documents\Internal\Compatibility\LegacyHostNodeStateAdapter;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Documents\Internal\Services\NodeVersioning;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Internal\Values;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Read-only evaluator that builds the unified resolved nodes[] companion for
 * the read surface. It walks each message's `content` document, and for
 * every `extension` node produces a ResolvedExtension keyed by the node's
 * instanceId: a render-only node passes its own attrs.data through, while a
 * stateful (storage:child_table) node has the kind's child-row `data` MERGED on
 * top of the node snapshot.
 *
 * It is a Service-layer evaluator: it persists nothing and accepts no Request.
 *
 * N+1 avoidance: resolveMany() collects the messages that reference each stateful
 * kind across ALL the visible messages, then loads the child rows in ONE query per
 * referenced child-model class (a whereIn over message_id, space-scoped), and groups
 * them by (message_id, instance_id) in memory — so a 50-message history page costs
 * one extra query per stateful kind it actually shows, and none for plain messages.
 */
final readonly class MessageExtensionResolver
{
    private NodeVersioning $versioning;

    public function __construct(
        private NodeRegistry $nodes,
        private CapabilityRegistry $capabilities,
    ) {
        $this->versioning = new NodeVersioning($nodes);
    }

    /**
     * Resolve the nodes[] for a single message (a one-message batch).
     *
     * @return list<ResolvedExtension>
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
     * @return array<array-key, list<ResolvedExtension>> message key (a bigint key is an int) => resolved nodes
     */
    public function resolveMany(iterable $messages, ?string $space = null): array
    {
        $messages = $this->index(messages: $messages);

        if ($messages === []) {
            return [];
        }

        $nodes = [];

        foreach ($messages as $key => $message) {
            $nodes[$key] = $this->document(message: $message)?->extensionNodes() ?? [];
        }

        $state = $this->loadChildState(messages: $messages, nodes: $nodes, space: $space);
        $state = [...$state, ...$this->loadOwnedState($nodes, SpaceId::from($space ?? 'default'))];

        $resolved = [];

        foreach ($nodes as $key => $attrsList) {
            // A bigint key comes back from the array as an int.
            $resolved[$key] = $this->resolveNodes(attrsList: $attrsList, key: (string) $key, state: $state);
        }

        return $resolved;
    }

    /**
     * @param  array<int, array<string, mixed>>  $attrsList  the message's extension node attrs
     * @param  array<string, array<string, array<string, mixed>>>  $state  childModel => "{messageKey}\0{instanceId}" => data
     * @return list<ResolvedExtension>
     */
    private function resolveNodes(array $attrsList, string $key, array $state): array
    {
        $resolved = [];

        foreach ($attrsList as $attrs) {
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

        $standing = $this->versioning->standing($attrs);
        $fallback = is_string($attrs['fallbackText'] ?? null) ? $attrs['fallbackText'] : null;

        // An unknown node is opaque: its stored data is shown untouched, with no child state merged over it.
        $data = $standing->known()
            ? $this->mergeChildState(
                slug: $slug,
                nodeData: $standing->data,
                messageKey: $messageKey,
                instanceId: $instanceId,
                state: $state,
            )
            : $standing->data;

        return new ResolvedExtension(
            type: $slug,
            version: $standing->version,
            instanceId: $instanceId,
            fallbackText: $fallback,
            data: $data,
            status: $standing->status,
            reason: $standing->reason,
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

        if (! $definition->usesChildState()) {
            return $nodeData;
        }

        if ($definition->stateStore !== null) {
            $rowData = $state['store:'.$definition->stateStore][$messageKey."\0".$slug."\0".$instanceId] ?? null;

            return is_array($rowData) ? [...$nodeData, ...$rowData] : $nodeData;
        }

        if ($definition->stateModel === null) {
            return $nodeData;
        }

        $rowData = $state[$definition->stateModel][$this->stateKey(messageKey: $messageKey, instanceId: $instanceId)] ?? null;

        if (! is_array($rowData)) {
            return $nodeData;
        }

        return [...$nodeData, ...$rowData];
    }

    /**
     * Load the child rows of the stateful kinds the visible documents reference, in one query per child-model class,
     * returning their `data` indexed by child model and a (messageKey, instanceId) composite. Only messages carrying a
     * node of that kind are queried, so a page of plain messages costs no query at all.
     *
     * @param  array<array-key, Message>  $messages
     * @param  array<array-key, array<int, array<string, mixed>>>  $nodes  message key => extension node attrs
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function loadChildState(array $messages, array $nodes, ?string $space): array
    {
        $wanted = $this->statefulReferences(messages: $messages, nodes: $nodes);

        if ($wanted === []) {
            return [];
        }

        if (! $this->capabilities->forSpace($space)->allowsRead(Capability::ExtensionChildStorage)) {
            return [];
        }

        $state = [];

        foreach ($wanted as $modelClass => $messageIds) {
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
     * One owner batch across all its slugs, chunked by references rather than by message or instance.
     *
     * @param  array<array-key, array<int, array<string, mixed>>>  $nodes
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function loadOwnedState(array $nodes, SpaceId $space): array
    {
        if (! $this->capabilities->forSpace($space->value)->allowsRead(Capability::ExtensionChildStorage)) {
            return [];
        }
        $groups = [];
        foreach ($nodes as $message => $attributes) {
            foreach ($attributes as $attrs) {
                $slug = $attrs['ext'] ?? null;

                if (! is_string($slug) || ! $this->nodes->has($slug) || ! $this->versioning->standing($attrs)->known()) {
                    continue;
                }
                $definition = $this->nodes->get($slug);

                if (! $definition->usesChildState() || $definition->stateStore === null) {
                    continue;
                }
                $reference = new NodeStateReference(MessageId::from($message), $slug, Values::string($attrs['instanceId']));
                $identity = $reference->message->value."\0".$slug."\0".$reference->instanceId;
                $groups[$definition->stateStore][$identity] = $reference;
            }
        }
        $state = [];
        foreach ($groups as $class => $references) {
            $store = resolve($class);

            if (! $store instanceof NodeStateStore) {
                throw new LogicException('Registered child-state owner must implement NodeStateStore.');
            }
            foreach (array_chunk($references, 500, true) as $chunk) {
                $seen = [];
                foreach ($store->readMany(new NodeStateReadBatch($space, array_values($chunk))) as $snapshot) {
                    $snapshot = $this->ownerSnapshot($snapshot);
                    $ref = $snapshot->reference;
                    $identity = $ref->message->value."\0".$ref->nodeSlug."\0".$ref->instanceId;

                    if (! isset($chunk[$identity]) || isset($seen[$identity])) {
                        throw new LogicException('Owner returned a duplicate or foreign child-state reference.');
                    }
                    $seen[$identity] = true;

                    if ($snapshot->version === $this->nodes->get($ref->nodeSlug)->version) {
                        $state['store:'.$class][$identity] = $snapshot->data;
                    }
                }
            }
        }

        return $state;
    }

    private function ownerSnapshot(mixed $snapshot): NodeStateSnapshot
    {
        if (! $snapshot instanceof NodeStateSnapshot) {
            throw new LogicException('Owner returned a mutable or invalid child-state result.');
        }

        return $snapshot;
    }

    /**
     * Child-model class => (message id => message key) of the messages whose document holds a node of a registered
     * stateful kind: exactly the rows {@see mergeChildState()} can consult.
     *
     * @param  array<array-key, Message>  $messages
     * @param  array<array-key, array<int, array<string, mixed>>>  $nodes
     * @return array<class-string<Model>, array<string, string>>
     */
    private function statefulReferences(array $messages, array $nodes): array
    {
        $wanted = [];

        foreach ($nodes as $key => $attrsList) {
            foreach ($attrsList as $attrs) {
                $slug = $attrs['ext'] ?? null;

                if (! is_string($slug) || ! $this->nodes->has($slug)) {
                    continue;
                }

                $definition = $this->nodes->get($slug);

                if ($definition->usesChildState() && $definition->stateModel !== null) {
                    /** @var class-string<Model> $model */
                    $model = $definition->stateModel;
                    $wanted[$model][Values::string($messages[$key]->getKey())] = (string) $key;
                }
            }
        }

        return $wanted;
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @param  array<int, int|string>  $messageIds
     * @param  array<string, string>  $idToKey  message id => message key
     * @return array<string, array<string, mixed>> "{messageKey}\0{instanceId}" => data
     */
    private function loadRowsFor(string $modelClass, array $messageIds, array $idToKey, ?string $space): array
    {
        $definition = null;
        foreach ($this->nodes->all() as $candidate) {
            if ($candidate->stateModel === $modelClass) {
                $definition = $candidate;

                break;
            }
        }

        if ($definition === null) {
            throw new LogicException('LEGACY_HOST_NODE_REQUIRED: no compiled legacy descriptor.');
        }
        $loaded = resolve(LegacyHostNodeStateAdapter::class)
            ->loadRows($definition, SpaceId::from($space ?? 'default'), array_values($messageIds));

        $rows = [];

        foreach ($loaded as $row) {
            /** @var Model $row */
            $messageId = Values::string($row->getAttribute('message_id'));
            $instanceId = Values::string($row->getAttribute('instance_id'));
            $key = $idToKey[$messageId] ?? null;

            if ($key === null) {
                continue;
            }

            $data = $row->getAttribute('data');
            $rows[$this->stateKey(messageKey: $key, instanceId: $instanceId)] = is_array($data) ? Values::record($data) : [];
        }

        return $rows;
    }

    /**
     * @param  iterable<int, Message>  $messages
     * @return array<array-key, Message>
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
        $content = $message->content;

        if (! is_array($content)) {
            return null;
        }

        return MessageDocument::fromArray($content);
    }

    private function key(Message $message): string
    {
        return Values::string($message->getKey());
    }

    private function stateKey(string $messageKey, string $instanceId): string
    {
        return $messageKey."\0".$instanceId;
    }
}
