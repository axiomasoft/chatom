<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Compatibility;

use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Documents\Enums\ReferencePolicy;
use Chatom\Documents\NodeDefinition;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Support\Internal\Values;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use LogicException;
use Packman\Attributes\Internal;

/** The permanent, exact external-host bridge. Constructing a model here grants no general SQL permission. */
#[Internal]
final readonly class LegacyHostNodeStateAdapter
{
    public const string MORPH_ALIAS = '/^[a-z][a-z0-9_.:-]{0,63}$/D';

    public function __construct(private RuntimeDefinitions $definitions, private CompiledSchema $schema, private SpaceRegistry $spaces, private SpaceTransactions $transactions) {}

    /** Resolve the compiled descriptor and its own external component BEFORE any query. */
    public function guard(NodeDefinition $definition, SpaceId $space, string $diagnostic): Model
    {
        $graph = $this->definitions->plugins;
        $owner = $graph->nodeOwners[$definition->slug] ?? null;
        $registered = $graph->nodes[$definition->slug] ?? null;
        $resolved = $this->spaces->get($space->value);
        $schemaSpace = $this->schema->space($resolved->aliasOfId() ?? $space->value);

        if ($registered !== $definition || $owner === null || ! isset($graph->pluginClasses[$owner])
            || FirstPartyOwners::contains($owner, $graph->pluginClasses[$owner])
            || ! $definition->usesChildState() || $definition->stateStore !== null || $definition->stateModel === null
            || ! $schemaSpace instanceof SchemaSpace || ! $this->schema->applies($schemaSpace->id, $definition->schemaComponent ?? '')) {
            throw new LogicException($diagnostic.': a compiled external-host legacy descriptor is required.');
        }
        $componentClass = null;
        foreach ($graph->schemaComponents as $class) {
            if (($graph->schemaOwners[$class] ?? null) === $owner && (new $class)->id() === $definition->schemaComponent) {
                $componentClass = $class;
            }
        }

        if ($componentClass === null) {
            throw new LogicException($diagnostic.': schema component belongs to another owner.');
        }
        $class = $definition->stateModel;
        $model = Values::model(method_exists($class, 'forSpace') ? $class::forSpace($schemaSpace) : new $class);
        $tables = array_map($schemaSpace->table(...), $this->schema->components[$definition->schemaComponent ?? throw new LogicException('Missing schema component.')]['tables']);

        if (! in_array($model->getTable(), $tables, true)
            || $model->getConnection() !== $this->transactions->connection($space)
            || (method_exists($model, 'chatomSpaceId') && ! in_array($model->chatomSpaceId(), [$space->value, $schemaSpace->id], true))) {
            throw new LogicException($diagnostic.': model table, space or connection differs from its external component.');
        }
        // Host subclasses retain the entity ownership recorded by its declaring package, even with a forged table.
        for ($entity = $model::class; $entity !== false; $entity = get_parent_class($entity)) {
            if (FirstPartyOwners::contains('', $entity)) {
                throw new LogicException($diagnostic.': first-party entity bindings cannot be child-state adapters.');
            }
        }

        return $model;
    }

    /** @param list<string|int> $messages
     * @return list<Model>
     */
    public function loadRows(NodeDefinition $definition, SpaceId $space, array $messages): array
    {
        $model = $this->guard($definition, $space, 'LEGACY_HOST_NODE_REQUIRED');

        return array_values($model->newQuery()->whereIn('message_id', $messages)->get()->all());
    }

    /** @phpstan-impure The external handler may remove or replace the row between reads. */
    public function find(NodeDefinition $definition, SpaceId $space, string $message, string $instance, bool $current = false): ?Model
    {
        $model = $this->guard($definition, $space, 'LEGACY_HOST_NODE_REQUIRED');

        $query = $model->newQuery()->whereIn('message_id', [$message])->whereIn('instance_id', [$instance]);

        if ($current) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    /** @param array<string, mixed> $attrs */
    public function persist(NodeDefinition $definition, SpaceId $space, string $message, array $attrs): void
    {
        $model = $this->guard($definition, $space, 'LEGACY_HOST_NODE_REQUIRED');
        $key = ['message_id' => $message, 'instance_id' => $attrs['instanceId']];
        $row = $model->newQuery()->whereIn('message_id', [$message])->whereIn('instance_id', [$attrs['instanceId']])->lockForUpdate()->first();
        $source = is_array($attrs['source'] ?? null) ? $attrs['source'] : [];
        $type = $definition->reference === ReferencePolicy::Snapshot ? null : ($source['type'] ?? null);
        $id = $source['id'] ?? null;

        if (! in_array($type, [null, '', $row?->getAttribute('source_type')], true)
            && (! is_string($type) || preg_match(self::MORPH_ALIAS, $type) !== 1)) {
            throw ValidationException::withMessages(['content' => ['An extension node source.type must be a morph alias ([a-z][a-z0-9_.:-]{0,63}), not a class name.']]);
        }
        $metadata = ['version' => $attrs['version'] ?? $definition->version,
            'source_type' => is_string($type) && $type !== '' ? $type : null,
            'source_id' => $definition->reference !== ReferencePolicy::Snapshot && (is_string($id) || is_int($id)) ? (string) $id : null];

        if ($row !== null) {
            $this->fillMetadata($row, $metadata);
            $row->save();

            return;
        }
        $model->newInstance([...$key, ...$metadata,
            'data' => $definition->reference === ReferencePolicy::Reference ? [] : ($attrs['data'] ?? [])])->save();
    }

    /**
     * Metadata belongs to the external model's schema, not base Model properties.
     * Keep its virtual fill/forceFill hooks and Eloquent's unguarded context.
     *
     * @param  array<string, mixed>  $metadata
     */
    private function fillMetadata(Model $row, array $metadata): void
    {
        $row->forceFill($metadata);
    }

    /** @param list<string> $retained */
    public function reconcile(NodeDefinition $definition, SpaceId $space, string $message, array $retained): void
    {
        $model = $this->guard($definition, $space, 'LEGACY_HOST_NODE_REQUIRED');
        $query = $model->newQuery()->whereIn('message_id', [$message]);

        if ($retained !== []) {
            $query->whereNotIn('instance_id', $retained);
        }
        $query->delete();
    }

    /** @return array{legacy_source_types?: int, status: string} */
    public function inspectStored(NodeDefinition $definition, SpaceId $space): array
    {
        $model = $this->guard($definition, $space, 'LEGACY_HOST_NODE_REQUIRED');
        $connection = $model->getConnection();

        if (! $connection->getSchemaBuilder()->hasTable($model->getTable())
            || ! $connection->getSchemaBuilder()->hasColumn($model->getTable(), 'source_type')) {
            return ['status' => 'skipped_schema_unavailable'];
        }
        $counts = $model->newQuery()->whereNotNull('source_type')->selectRaw('source_type, count(*) as row_count')
            ->groupBy('source_type')->toBase()->pluck('row_count', 'source_type');
        $legacy = 0;
        foreach ($counts as $type => $count) {
            if (preg_match(self::MORPH_ALIAS, (string) $type) !== 1) {
                $legacy += Values::integer($count);
            }
        }

        return ['legacy_source_types' => $legacy, 'status' => $legacy > 0 ? 'legacy' : 'ok'];
    }
}
