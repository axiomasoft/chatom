<?php

// docs/reference/data-model.md: the block between the generated markers is rendered from the schema steps (what
// RecordingSchemaWriter records for all compiled spaces, with shared components shown once); --check exits 1 when stale or a
// "query -> index" row of the hand-written table names an index or table the recorded schema does not have.
//
//   php scripts/generate-data-model-doc.php [--check]

declare(strict_types=1);

use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Tests\Arch\Support\OwnersCatalogue;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../vendor/autoload.php';

$root = dirname(__DIR__);
$path = $root.'/docs/reference/data-model.md';
$check = in_array('--check', $argv, true);
$begin = '<!-- generated:data-model -->';
$end = '<!-- /generated:data-model -->';

$catalogue = OwnersCatalogue::fromRoot($root);
$app = (require __DIR__.'/all-modules-application.php')($catalogue->providers());
$app->make(Kernel::class)->bootstrap();
$compiled = $app->make(RuntimeDefinitions::class)->compiledSchema;

// Document the actual compiled graph and fail if an owned component was not registered.
$documented = array_keys($compiled->components);
$catalogued = array_merge(...array_map(
    static fn (array $categories): array => $categories['schema-components'], array_values($catalogue->declarations()),
));
sort($documented);
sort($catalogued);

if ($documented !== $catalogued) {
    fwrite(STDERR, 'data-model: documented components ['.implode(', ', $documented).'] differ from the ownership catalogue ['.implode(', ', $catalogued)."]\n");
    exit(1);
}

require_once __DIR__.'/docs/data-model-document.php';
[$rendered, $all] = chatomDataModelDocument($compiled);
$generated = $begin."\n\n".$rendered.$end;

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
if (preg_match_all('/^\| (?!Query|---)([^|]+) \| `([a-z_]+)` \| ([^|]+) \|$/m', substr($updated, 0, $start), $rows, PREG_SET_ORDER) !== false) {
    foreach ($rows as $row) {
        $matches = array_filter($all, static fn (array $record): bool => str_ends_with($record['name'], '_'.$row[2]));

        if ($matches === []) {
            fwrite(STDERR, "data-model-doc: query table [{$row[2]}] is not in the recorded schema\n");
            $failed = true;

            continue;
        }

        preg_match_all('/`([a-z_]+)`/', $row[3], $names);

        foreach ($names[1] as $index) {
            $found = false;

            foreach ($matches as $record) {
                $name = $record['name'];
                $indexes = $record['definition']['indexes'];
                $found = $found || isset($indexes[$name.'_'.$index]) || array_key_exists($name.'_'.$index, $indexes);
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
