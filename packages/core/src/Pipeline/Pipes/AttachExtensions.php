<?php

declare(strict_types=1);

namespace Chatom\Pipeline\Pipes;

use Chatom\Contracts\Messages\MessagePipe;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Pipeline\SendContext;
use Chatom\Support\ExtensionRegistry;
use Chatom\Support\ExtensionTypeDefinition;
use Closure;
use Illuminate\Database\Eloquent\Model;

/**
 * Pipe 7c — persists the typed child row for every STATEFUL extension node in the
 * just-stored message's document (Part A3/A6). Runs AFTER PersistMessage (the
 * boundary) and alongside PersistMentions, so it executes SYNCHRONOUSLY inside the
 * send transaction: a child row commits together with its message, never as a
 * deferred afterCommit side-effect, and an invalid send (rolled back before the
 * boundary) leaves no orphan rows.
 *
 * The document has already been validated by ValidateContent (the node allowlist,
 * the per-payload rules()), so this pipe only reads the registered definitions and
 * writes state. For each `extension` node:
 *   - resolve its definition from the ExtensionRegistry;
 *   - storage:child_table  → write/refresh the kind's typed child row keyed by the
 *                            node's instanceId (the row an action handler mutates
 *                            in Slice 6 — TODO(slice-6));
 *   - inline / attachment  → no row (the payload already rides in the node attrs).
 *
 * Idempotent on (panel, message_id, instance_id) via updateOrCreate, exactly like
 * the reaction/mention unique pattern: an idempotent resend — where PersistMessage
 * returned the already-stored message — re-writes the same row without duplicating
 * it and without trampling state an action may have advanced (only the snapshot
 * `data`/`source` derived from the node are touched on create).
 */
final readonly class AttachExtensions implements MessagePipe
{
    public function __construct(
        private ExtensionRegistry $extensions,
        private SendContext $context,
    ) {}

    public function handle(SendMessageData $data, Closure $next): mixed
    {
        if ($this->context->hasMessage() && $data->content !== null) {
            $this->persistNodes(data: $data);
        }

        return $next($data);
    }

    private function persistNodes(SendMessageData $data): void
    {
        $messageId = (string) $this->context->message()->getKey();
        $panel = $data->panel ?? 'default';

        foreach ($data->content->extensionNodes() as $attrs) {
            $slug = $attrs['ext'] ?? null;

            if (! is_string($slug) || ! $this->extensions->has($slug)) {
                continue;
            }

            $definition = $this->extensions->get($slug);

            if (! $definition->usesChildTable()) {
                continue;
            }

            $this->writeRow(
                definition: $definition,
                attrs: $attrs,
                messageId: $messageId,
                panel: $panel,
            );
        }
    }

    /**
     * Write (or idempotently refresh) the kind's typed child row keyed by the
     * node's instanceId. The initial `data` is the node's snapshot (attrs.data per
     * the payload contract); the reference policy decides whether the consumer's
     * source pointer is stored alongside it.
     *
     * @param  array<string, mixed>  $attrs
     */
    private function writeRow(
        ExtensionTypeDefinition $definition,
        array $attrs,
        string $messageId,
        string $panel,
    ): void {
        $instanceId = $attrs['instanceId'] ?? null;

        if (! is_string($instanceId) || $instanceId === '') {
            return;
        }

        $model = $this->childModel(definition: $definition);

        /** @var array<string, mixed> $values */
        $values = [
            'version' => $this->version(attrs: $attrs, definition: $definition),
            'data' => $this->snapshotData(attrs: $attrs, definition: $definition),
            ...$this->sourcePointer(attrs: $attrs, definition: $definition),
        ];

        $model->newQuery()->updateOrCreate(
            attributes: [
                'panel' => $panel,
                'message_id' => $messageId,
                'instance_id' => $instanceId,
            ],
            values: $values,
        );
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
    private function snapshotData(array $attrs, ExtensionTypeDefinition $definition): array
    {
        if ($definition->referencePolicy === ExtensionTypeDefinition::POLICY_REFERENCE) {
            return [];
        }

        return is_array($attrs['data'] ?? null) ? $attrs['data'] : [];
    }

    /**
     * The COLD source pointer columns per the reference policy (Q4): `reference`
     * and `both` persist the consumer model's {type,id} for live read-through;
     * `snapshot` keeps none (the frozen data stands alone). The morph is cold and
     * optional — never an FK to a chatom hot table — so an absent/partial source
     * simply leaves the columns null.
     *
     * @param  array<string, mixed>  $attrs
     * @return array<string, string|null>
     */
    private function sourcePointer(array $attrs, ExtensionTypeDefinition $definition): array
    {
        if ($definition->referencePolicy === ExtensionTypeDefinition::POLICY_SNAPSHOT) {
            return ['source_type' => null, 'source_id' => null];
        }

        $source = is_array($attrs['source'] ?? null) ? $attrs['source'] : [];

        $type = $source['type'] ?? null;
        $id = $source['id'] ?? null;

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
    private function version(array $attrs, ExtensionTypeDefinition $definition): int
    {
        return is_int($attrs['version'] ?? null) ? $attrs['version'] : $definition->version;
    }

    /**
     * A fresh instance of the kind's typed child Eloquent model (guaranteed
     * non-null by ExtensionTypeDefinition::guard for a child_table kind). A
     * prefixed panel supplies its own per-panel child subclass through that
     * panel's `extensions` config block, so resolving the class from the
     * definition keeps the write panel-aware without a hardcoded table name.
     */
    private function childModel(ExtensionTypeDefinition $definition): Model
    {
        /** @var class-string<Model> $class */
        $class = $definition->model;

        return new $class;
    }
}
