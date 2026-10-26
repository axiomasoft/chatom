<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Services;

use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Enums\ReferencePolicy;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Documents\NodeDefinition;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Support\Internal\Values;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * The single owner of the stateful-extension child-row write. Both
 * the send pipe (PersistExtensionNodeState) and the edit path (MessageService::edit) drive
 * their child-row persistence through here so the column shape and idempotency seam
 * live in ONE place — the per-node updateOrCreate keyed by (message_id,
 * instance_id) is not duplicated across the two callers.
 *
 * Two entry points:
 *   - persist()    — write/refresh the child row for every storage:child_table node
 *                    in a document (the send path: nodes only ever appear).
 *   - reconcile()  — persist() PLUS delete child rows whose instance_id no longer
 *                    appears in the (edited) document, so an edit that removes an
 *                    extension cleans up its row (the edit path).
 *
 * It persists state but makes no business decision and dispatches no event — it is
 * a write-side helper that runs INSIDE the caller's transaction (the send pipeline
 * transaction or the edit transaction), exactly like a store repository.
 */
final readonly class ExtensionChildWriter
{
    /** The grammar of a stored source type: a morph alias, never a class name. */
    public const string MORPH_ALIAS = '/^[a-z][a-z0-9_.:-]{0,63}\z/';

    public function __construct(
        private NodeRegistry $nodes,
    ) {}

    /**
     * Write/refresh the typed child row for every stateful extension node in the
     * document, keyed by the node's instanceId. Idempotent on
     * (message_id, instance_id) via updateOrCreate. Returns the set of
     * stateful instanceIds the document carries (the survivors a reconcile keeps).
     *
     * @return array<int, string>
     */
    public function persist(MessageDocument $document, string $messageId, string $space): array
    {
        $kept = [];

        foreach ($document->extensionNodes() as $attrs) {
            $definition = $this->statefulDefinition(attrs: $attrs);

            if (! $definition instanceof NodeDefinition) {
                continue;
            }

            $instanceId = $this->instanceId(attrs: $attrs);

            if ($instanceId === null) {
                continue;
            }

            $this->writeRow(
                definition: $definition,
                attrs: $attrs,
                instanceId: $instanceId,
                messageId: $messageId,
                space: $space,
            );

            $kept[$definition->stateModel.':'.$instanceId] = $instanceId;
        }

        return array_values($kept);
    }

    /**
     * Persist the document's stateful nodes AND drop any child row whose instance_id
     * no longer appears in the document — the edit-path reconcile. A removed
     * extension's row dies with the edit, a new instance's row is created, an
     * existing instance's row is refreshed. Runs inside the edit transaction.
     */
    public function reconcile(MessageDocument $document, string $messageId, string $space): void
    {
        $survivors = $this->persist(document: $document, messageId: $messageId, space: $space);

        foreach ($this->statefulModels() as $modelClass) {
            $query = Values::model(method_exists($modelClass, 'forSpace') ? $modelClass::forSpace(resolve(CompiledSchema::class)->space(resolve(SpaceRegistry::class)->get($space)->aliasOfId() ?? $space)) : new $modelClass)->newQuery();
            $query->getQuery()->where('message_id', $messageId);

            if ($survivors !== []) {
                $query->whereNotIn('instance_id', $survivors);
            }

            $query->delete();
        }
    }

    /**
     * Resolve the stateful (storage:child_table) definition for a node, or null when
     * the node carries no slug, an unregistered slug, or a render-only kind that
     * writes no row.
     *
     * @param  array<string, mixed>  $attrs
     */
    private function statefulDefinition(array $attrs): ?NodeDefinition
    {
        $slug = $attrs['ext'] ?? null;

        if (! is_string($slug) || ! $this->nodes->has($slug)) {
            return null;
        }

        $definition = $this->nodes->get($slug);

        return $definition->usesChildState() && $definition->stateStore === null ? $definition : null;
    }

    /**
     * Write the kind's typed child row keyed by the node's instanceId, distinguishing
     * CREATE from UPDATE: a body-only edit that re-carries the same
     * extension node must NOT reset the row's accumulated state.
     *
     *   - CREATE (no row yet, the send / PersistExtensionNodeState path): SEED `data` from the
     *     node snapshot (attrs.data per the payload contract).
     *   - UPDATE (the row already exists, an edit re-carrying the instance): PRESERVE
     *     the accumulated `data` (e.g. poll votes / the counter tally) and refresh only
     *     `version` + the cold `source_*` pointer. Re-seeding `data` from the snapshot
     *     here would ZERO accumulated state on a lossless body edit.
     *
     * @param  array<string, mixed>  $attrs
     */
    private function writeRow(
        NodeDefinition $definition,
        array $attrs,
        string $instanceId,
        string $messageId,
        string $space,
    ): void {
        $key = [
            'message_id' => $messageId,
            'instance_id' => $instanceId,
        ];

        $query = $this->childModel(definition: $definition, space: $space)->newQuery();
        $query->getQuery()->where($key);
        $existing = $query->first();

        if ($existing instanceof Model) {
            // UPDATE: keep the accumulated `data`, refresh metadata only.
            /** @var array<string, mixed> $metadata */
            $metadata = [
                'version' => $this->version(attrs: $attrs, definition: $definition),
                ...$this->sourcePointer(attrs: $attrs, definition: $definition, stored: $existing->getAttribute('source_type')),
            ];

            $existing->forceFill($metadata)->save();

            return;
        }

        // CREATE: seed `data` from the node snapshot for a genuinely-new instance.
        /** @var array<string, mixed> $values */
        $values = [
            ...$key,
            'version' => $this->version(attrs: $attrs, definition: $definition),
            'data' => $this->snapshotData(attrs: $attrs, definition: $definition),
            ...$this->sourcePointer(attrs: $attrs, definition: $definition),
        ];

        $this->childModel(definition: $definition, space: $space)->newQuery()->create($values);
    }

    /**
     * The snapshot state seeded onto the child row at attach time. Under the
     * `reference`-only policy the node carries no self-contained snapshot (render
     * reads through the live source), so the row's `data` starts empty; under
     * `snapshot`/`both` the node's attrs.data IS the frozen state.
     *
     * @param  array<string, mixed>  $attrs
     * @return array<string, mixed>
     */
    private function snapshotData(array $attrs, NodeDefinition $definition): array
    {
        if ($definition->reference === ReferencePolicy::Reference) {
            return [];
        }

        return is_array($attrs['data'] ?? null) ? Values::record($attrs['data']) : [];
    }

    /**
     * The COLD source pointer columns per the reference policy: `reference` and
     * `both` persist the consumer model's {type,id} for live read-through; `snapshot`
     * keeps none. The morph is cold and optional — never an FK to a chatom hot table. The type is a morph alias:
     * a class name would break the stored row when the consumer renames the class, so it is refused
     * (`validation_failed`); rows stored before that rule are read as they are and listed by chatom:doctor, and an edit
     * that re-carries the type such a row already holds is accepted unchanged.
     *
     * @param  array<string, mixed>  $attrs
     * @return array<string, string|null>
     */
    private function sourcePointer(array $attrs, NodeDefinition $definition, mixed $stored = null): array
    {
        if ($definition->reference === ReferencePolicy::Snapshot) {
            return ['source_type' => null, 'source_id' => null];
        }

        $source = is_array($attrs['source'] ?? null) ? $attrs['source'] : [];

        $type = $source['type'] ?? null;
        $id = $source['id'] ?? null;

        if (! in_array($type, [null, '', $stored], true) && (! is_string($type) || preg_match(self::MORPH_ALIAS, $type) !== 1)) {
            throw ValidationException::withMessages([
                'content' => ['An extension node source.type must be a morph alias ([a-z][a-z0-9_.:-]{0,63}), not a class name.'],
            ]);
        }

        return [
            'source_type' => is_string($type) && $type !== '' ? $type : null,
            'source_id' => is_string($id) || is_int($id) ? (string) $id : null,
        ];
    }

    /**
     * The node's declared schema version, falling back to the definition's version.
     *
     * @param  array<string, mixed>  $attrs
     */
    private function version(array $attrs, NodeDefinition $definition): int
    {
        return is_int($attrs['version'] ?? null) ? $attrs['version'] : $definition->version;
    }

    /**
     * The node's instanceId, or null when absent/empty (a malformed node the write
     * boundary already rejected — skipped here defensively).
     *
     * @param  array<string, mixed>  $attrs
     */
    private function instanceId(array $attrs): ?string
    {
        $instanceId = $attrs['instanceId'] ?? null;

        return is_string($instanceId) && $instanceId !== '' ? $instanceId : null;
    }

    /**
     * The distinct child-model classes of every registered stateful kind — the set
     * of tables reconcile() prunes removed instances from.
     *
     * @return array<int, class-string<Model>>
     */
    private function statefulModels(): array
    {
        $models = [];

        foreach ($this->nodes->all() as $definition) {
            if ($definition->usesChildState() && $definition->stateModel !== null) {
                /** @var class-string<Model> $model */
                $model = $definition->stateModel;
                $models[$model] = $model;
            }
        }

        return array_values($models);
    }

    /**
     * A fresh instance of the kind's typed child Eloquent model (guaranteed non-null
     * by NodeDefinition::guard for a child_table kind). A prefixed space
     * supplies its own per-space child subclass through that space's `nodes`
     * config block, so resolving the class from the definition keeps the write
     * space-aware without a hardcoded table name.
     */
    private function childModel(NodeDefinition $definition, string $space): Model
    {
        /** @var class-string<Model> $class */
        $class = $definition->stateModel;

        return Values::model(method_exists($class, 'forSpace') ? $class::forSpace(resolve(CompiledSchema::class)->space(resolve(SpaceRegistry::class)->get($space)->aliasOfId() ?? $space)) : new $class);
    }
}
