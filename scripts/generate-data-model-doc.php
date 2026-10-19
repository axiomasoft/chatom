<?php

// docs/reference/data-model.md: the block between the generated markers is rendered from the schema steps (what
// RecordingSchemaWriter records for the default and forum spaces); --check exits 1 when it is stale and when a
// "query -> index" row of the hand-written table names an index or table the recorded schema does not have.
//
//   php scripts/generate-data-model-doc.php [--check]

declare(strict_types=1);

use Chatom\Attachments\Internal\Schema\AttachmentsSchemaComponent;
use Chatom\Forum\Internal\Schema\ForumSchemaComponent;
use Chatom\Poll\Internal\Schema\PollSchemaComponent;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Schema\Internal\Components\AuditSchemaComponent;
use Chatom\Schema\Internal\Components\CoreSchemaComponent;
use Chatom\Schema\Internal\Components\RegistrySchemaComponent;
use Chatom\Schema\Internal\Services\ConnectionIdentity;
use Chatom\Schema\Internal\Services\RecordingSchemaWriter;
use Chatom\Schema\Internal\Services\SchemaCompiler;
use Chatom\Schema\Internal\Services\SpaceSchemaFactory;
use Chatom\Tests\Arch\Support\OwnersCatalogue;
use Chatom\Webhooks\Internal\Schema\WebhooksSchemaComponent;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\SQLiteConnection;

require __DIR__.'/../vendor/autoload.php';

$root = dirname(__DIR__);
$path = $root.'/docs/reference/data-model.md';
$check = in_array('--check', $argv, true);
$begin = '<!-- generated:data-model -->';
$end = '<!-- /generated:data-model -->';

// The documented components are every schema component the ownership catalogue assigns to an owner.
$documented = ['core', 'audit', 'registry', 'attachments', 'webhooks', 'poll', 'forum'];
$catalogued = array_merge(...array_map(
    static fn (array $categories): array => $categories['schema-components'], array_values(OwnersCatalogue::fromRoot($root)->declarations()),
));
sort($documented);
sort($catalogued);

if ($documented !== $catalogued) {
    fwrite(STDERR, 'data-model: documented components ['.implode(', ', $documented).'] differ from the ownership catalogue ['.implode(', ', $catalogued)."]\n");
    exit(1);
}

$connection = new SQLiteConnection(new PDO('sqlite::memory:'), ':memory:', '', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$compiled = (new SchemaCompiler)->compile(
    [new CoreSchemaComponent, new AuditSchemaComponent, new RegistrySchemaComponent, new AttachmentsSchemaComponent, new WebhooksSchemaComponent, new PollSchemaComponent, new ForumSchemaComponent('forum')],
    [new SchemaSpace('default', true, 'doc', '', IdStrategy::Uuid7, 'chatom'), new SchemaSpace('forum', false, 'doc', '', IdStrategy::Uuid7, 'chatom_forum')],
    ['doc' => ConnectionIdentity::of('doc', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''])],
);

/** @return array{0: array<string, array<string, mixed>>, 1: array<string, string>} recorded tables by database name and their owning component */
$record = static function (string $spaceId) use ($compiled, $connection): array {
    $space = $compiled->space($spaceId);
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

$render = static function (string $heading, array $tables, array $owner, ?string $only) use ($type, $default): string {
    $out = "### {$heading}\n\n";

    foreach ($tables as $name => $table) {
        if ($only !== null && $owner[$name] !== $only) {
            continue;
        }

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

[$defaultTables, $defaultOwner] = $record('default');
[$forumTables, $forumOwner] = $record('forum');
$generated = $begin."\n\n".$render('Default space (`chatom_` tables)', $defaultTables, $defaultOwner, null)
    .$render('Forum space (`chatom_forum_` tables owned by the `forum` component; the core tables repeat the default space)', $forumTables, $forumOwner, 'forum')
    .$end;

$document = (string) file_get_contents($path);
$start = strpos($document, $begin);
$finish = strpos($document, $end);

if ($start === false || $finish === false || $finish < $start) {
    fwrite(STDERR, "data-model-doc: missing or invalid generated block markers\n");
    exit(1);
}

$updated = substr($document, 0, $start).$generated.substr($document, $finish + strlen($end));
$failed = false;

// Every "| query | `table` | `index`, `index` |" row of the hand-written table must name a recorded table and index.
$all = [...$defaultTables, ...$forumTables];

if (preg_match_all('/^\| (?!Query|---)([^|]+) \| `([a-z_]+)` \| ([^|]+) \|$/m', substr($updated, 0, $start), $rows, PREG_SET_ORDER) !== false) {
    foreach ($rows as $row) {
        $matches = array_filter(array_keys($all), static fn (string $name): bool => str_ends_with($name, '_'.$row[2]));

        if ($matches === []) {
            fwrite(STDERR, "data-model-doc: query table [{$row[2]}] is not in the recorded schema\n");
            $failed = true;

            continue;
        }

        preg_match_all('/`([a-z_]+)`/', $row[3], $names);

        foreach ($names[1] as $index) {
            $found = false;

            foreach ($matches as $table) {
                $found = $found || isset($all[$table]['indexes'][$table.'_'.$index]) || array_key_exists($table.'_'.$index, $all[$table]['indexes']);
            }

            if (! $found) {
                fwrite(STDERR, "data-model-doc: index [{$index}] of [{$row[2]}] is not in the recorded schema\n");
                $failed = true;
            }
        }
    }
}

if ($check) {
    $stale = $updated !== $document;
    echo $stale ? "data-model-doc: stale\n" : "data-model-doc: ok\n";
    exit($stale || $failed ? 1 : 0);
}

file_put_contents($path, $updated);
echo "data-model-doc: written\n";
exit($failed ? 1 : 0);
