<?php

declare(strict_types=1);

use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Services\RecordingSchemaWriter;
use Chatom\Schema\Internal\Services\SpaceSchemaFactory;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\SQLiteConnection;

/**
 * Document every applicable component once, starting with the default space. Shared components are omitted from later
 * sections; every physical table remains available for query/index validation, including names reused on connections.
 *
 * @return array{string, list<array{name: string, definition: array<string, mixed>}>}
 */
function chatomDataModelDocument(CompiledSchema $compiled): array
{
    $connection = new SQLiteConnection(new PDO('sqlite::memory:'), ':memory:', '', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);

    /** @return array{0: array<string, array<string, mixed>>, 1: array<string, string>} recorded tables by database name and their owning component */
    $record = static function (string $spaceId) use ($compiled, $connection): array {
        $space = $compiled->space($spaceId) ?? throw new LogicException('Unknown compiled space ['.$spaceId.']');
        $writer = new RecordingSchemaWriter($connection);
        $owner = [];

        foreach ($compiled->plan($spaceId) as $step) {
            $before = array_keys($writer->schema->tables);
            (new $step->class)->up(SpaceSchemaFactory::make($space, $step->component, $compiled->components[$step->component]['tables'], $compiled->referenceable($step->component), $writer));

            foreach (array_diff(array_keys($writer->schema->tables), $before) as $table) {
                $owner[$table] = $step->component;
            }
        }

        return [$writer->schema->tables, $owner];
    };

    $type = static function (array $column): string {
        $name = $column['type'];

        return match ($name) {
            'string', 'char' => $name.'('.($column['length'] ?? 255).')',
            'decimal' => 'decimal('.($column['total'] ?? 8).','.($column['places'] ?? 2).')',
            default => $name.(($column['unsigned'] ?? false) ? ' unsigned' : ''),
        };
    };
    $grammar = $connection->getQueryGrammar();
    $default = static function (array $column) use ($grammar): string {
        if (! array_key_exists('default', $column)) {
            return '—';
        }

        $value = $column['default'];

        return '`'.(is_bool($value) ? ($value ? 'true' : 'false') : (string) ($value instanceof Expression ? $value->getValue($grammar) : $value)).'`';
    };

    $render = static function (string $heading, array $tables, array $owner) use ($type, $default): string {
        $out = "### {$heading}\n\n";

        foreach ($tables as $name => $table) {
            $out .= "#### `{$name}` — component `{$owner[$name]}`\n\n| Column | Type | Null | Default |\n| --- | --- | --- | --- |\n";

            foreach ($table['columns'] as $column => $shape) {
                $out .= "| `{$column}` | {$type($shape)} | ".($shape['nullable'] ? 'yes' : 'no')." | {$default($shape)} |\n";
            }

            $out .= "\nPrimary key: ".($table['primary'] === [] ? '—' : '`'.implode('`, `', $table['primary']).'`').".\n\n";

            if ($table['indexes'] !== []) {
                $out .= "| Index | Columns | Unique |\n| --- | --- | --- |\n";

                foreach ($table['indexes'] as $index => $definition) {
                    $out .= "| `{$index}` | `".implode('`, `', $definition['columns']).'` | '.($definition['unique'] ? 'yes' : 'no')." |\n";
                }

                $out .= "\n";
            }

            if ($table['foreign'] !== []) {
                $out .= "| Foreign key | Columns | References | On delete |\n| --- | --- | --- | --- |\n";

                foreach ($table['foreign'] as $key => $definition) {
                    $out .= "| `{$key}` | `".implode('`, `', $definition['columns'])."` | `{$definition['on']}`(`".implode('`, `', $definition['references'])."`) | {$definition['on_delete']} |\n";
                }

                $out .= "\n";
            }

            if ($table['objects'] !== []) {
                $out .= "| Object | Kind | Definition |\n| --- | --- | --- |\n";

                foreach ($table['objects'] as $object => $definition) {
                    $out .= "| `{$object}` | {$definition['kind']} | `".str_replace('|', '\\|', preg_replace('/\s+/', ' ', trim($definition['definition'])) ?? '')."` |\n";
                }

                $out .= "\n";
            }
        }

        return $out;
    };

    $spaces = $compiled->spaces;
    uasort($spaces, static fn (SchemaSpace $a, SchemaSpace $b): int => ($b->isDefault <=> $a->isDefault) ?: strcmp($a->id, $b->id));
    $documented = [];
    $rendered = '';
    $all = [];

    foreach ($spaces as $spaceId => $space) {
        [$tables, $owners] = $record($spaceId);

        foreach ($tables as $name => $definition) {
            $all[] = ['name' => $name, 'definition' => $definition];
        }

        $visible = array_filter($tables, static fn (string $name): bool => ! isset($documented[$owners[$name]]), ARRAY_FILTER_USE_KEY);

        if ($visible === []) {
            continue;
        }

        $heading = $space->isDefault ? 'Default space' : ucfirst($spaceId).' space';
        $prefix = $space->connectionPrefix.$space->tablePrefix.'_';
        $components = array_values(array_unique(array_map(static fn (string $name): string => $owners[$name], array_keys($visible))));

        if (! $space->isDefault && count($components) === 1) {
            $heading .= ' (`'.$prefix.'` tables owned by the `'.$components[0].'` component; the core tables repeat the default space)';
        } else {
            $heading .= ' (`'.$prefix.'` tables)';
        }
        $rendered .= $render($heading, $visible, $owners);

        foreach (array_keys($visible) as $name) {
            $documented[$owners[$name]] = true;
        }
    }

    return [$rendered, $all];
}
