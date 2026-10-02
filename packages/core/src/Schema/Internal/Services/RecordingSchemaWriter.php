<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Services;

use Chatom\Schema\Internal\Contracts\SchemaWriter;
use Chatom\Schema\Internal\Data\ExpectedSchema;
use Chatom\Schema\Internal\Data\SchemaObject;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use LogicException;

/**
 * Replays steps into an ExpectedSchema without executing anything: Blueprints are built against the space connection
 * only to read their columns and commands. The connection is never written to (backfill() is skipped).
 */
final readonly class RecordingSchemaWriter implements SchemaWriter
{
    public ExpectedSchema $schema;

    public function __construct(private Connection $connection)
    {
        // Blueprint reads the schema grammar, which Laravel sets lazily with the first schema builder.
        $connection->getSchemaBuilder();
        $this->schema = new ExpectedSchema;
    }

    public function connection(): Connection
    {
        return $this->connection;
    }

    public function create(string $table, Closure $define): void
    {
        $name = $this->connection->getTablePrefix().$table;

        if (isset($this->schema->tables[$name])) {
            throw new LogicException("Recorded schema already has table [{$name}].");
        }

        $this->schema->tables[$name] = ['columns' => [], 'primary' => [], 'indexes' => [], 'foreign' => [], 'objects' => []];
        $this->apply($name, new Blueprint($this->connection, $table, static function (Blueprint $blueprint) use ($define): void {
            // As Schema\Builder::create(): without the create command, columns would also be queued as commands.
            $blueprint->create();
            $define($blueprint);
        }));
    }

    public function alter(string $table, Closure $define): void
    {
        $name = $this->connection->getTablePrefix().$table;

        if (! isset($this->schema->tables[$name])) {
            throw new LogicException("Recorded schema has no table [{$name}] to alter.");
        }

        $this->apply($name, new Blueprint($this->connection, $table, $define));
    }

    public function drop(string $table): void
    {
        unset($this->schema->tables[$this->connection->getTablePrefix().$table]);
    }

    public function createObject(SchemaObject $object): void
    {
        if ($object->kind === SchemaObject::CHECK && $this->connection->getDriverName() === 'sqlite') {
            return;
        }

        $this->schema->tables[$this->connection->getTablePrefix().$object->table]['objects'][$object->name] = ['kind' => $object->kind, 'definition' => $object->kind === SchemaObject::CHECK ? $object->expression : $object->up];
    }

    public function dropObject(SchemaObject $object): void
    {
        unset($this->schema->tables[$this->connection->getTablePrefix().$object->table]['objects'][$object->name]);
    }

    public function backfill(Closure $work): void {}

    private function apply(string $name, Blueprint $blueprint): void
    {
        $table = &$this->schema->tables[$name];

        foreach ($blueprint->getColumns() as $column) {
            if (($column->change ?? false) !== true && isset($table['columns'][$column->get('name')])) {
                throw new LogicException("Recorded table [{$name}] already has column [{$column->get('name')}].");
            }

            $table['columns'][$column->get('name')] = [...$column->getAttributes(), 'type' => (string) $column->get('type'), 'nullable' => ($column->nullable ?? false) === true];

            if (in_array($column->get('type'), ['string', 'char', 'text'], true) || ($column->get('type') === 'uuid' && $this->connection->getDriverName() === 'mysql')) {
                // Explicit PG collations need a schema-qualified proof; unsupported ones are refused below.
                $table['columns'][$column->get('name')]['effectiveCollation'] = $this->connection->getDriverName() === 'pgsql'
                    ? ($column->get('collation') === null ? 'pg_catalog.default' : null)
                    : ($column->get('collation') ?? ($blueprint->collation ?: $this->connection->getConfig('collation')));
            }

            if (($column->autoIncrement ?? false) === true) {
                $table['primary'] = [$column->get('name')];
                $table['primary_definition'] = ['name' => 'primary', 'columns' => [$column->get('name')], 'index' => null];
            }
        }

        foreach ($blueprint->getCommands() as $command) {
            if ($command instanceof ColumnDefinition) {
                continue;
            }

            $columns = array_values((array) $command->get('columns'));

            if (in_array($command->get('name'), ['primary', 'unique', 'index'], true)) {
                // Retain definition attrs even where this narrow proof cannot establish equivalence.
                $table['index_definitions'][$command->get('index')] = $command->getAttributes();

                if ($command->get('name') === 'primary') {
                    $table['primary_definition'] = $command->getAttributes();
                }
            }

            match ($command->get('name')) {
                'create' => null,
                'primary' => $table['primary'] = $columns,
                'index', 'unique' => $table['indexes'][$command->get('index')] = ['columns' => $columns, 'unique' => $command->get('name') === 'unique'],
                'foreign' => $table['foreign'][$command->get('index')] = [
                    'columns' => $columns,
                    'on' => $this->connection->getTablePrefix().$command->get('on'),
                    'references' => array_values((array) $command->get('references')),
                    'on_delete' => strtolower((string) ($command->get('onDelete', 'no action'))),
                    'on_update' => strtolower((string) ($command->get('onUpdate', 'no action'))),
                    // Preserve ALL definition attributes; unknown modifiers may never disappear in proof.
                    'definition' => $command->getAttributes(),
                ],
                'dropColumn' => $table['columns'] = array_diff_key($table['columns'], array_flip($columns)),
                'dropIndex', 'dropUnique' => $this->forget($table['indexes'], (string) $command->get('index'), $name),
                'dropForeign' => $this->forget($table['foreign'], (string) $command->get('index'), $name),
                'dropPrimary' => $table['primary'] = [],
                default => throw new LogicException("Recording does not model the [{$command->get('name')}] command (table [{$name}]); extend RecordingSchemaWriter together with the step."),
            };
        }
    }

    /** @param  array<string, mixed>  $list */
    private function forget(array &$list, string $key, string $table): void
    {
        if (! array_key_exists($key, $list)) {
            throw new LogicException("Recorded table [{$table}] has no [{$key}] to drop.");
        }

        unset($list[$key]);
    }
}
