<?php

// P07 repository facts. Design time: scans the pre-P02 tree and projects each src file onto its final FQCN
// (artifacts/P04-design/facts/inventory-final.tsv). Execution time (after P06): --tree=final scans the real tree,
// where names are final and the discriminator column is already called `space` (P03.3).
//
//   php plans/…/artifacts/P07-design/scripts/p07-facts.php [--tree=final] [--out=DIR]
//
// Writes discriminator-sites.tsv, actor-column-sites.tsv, legacy-schema-refs.tsv, table-constant-sites.tsv and prints
// a JSON summary. Every row: path, line, package, final name, kind, detail, item.

declare(strict_types=1);

$root = getcwd();
$opts = getopt('', ['tree::', 'out::']);
$final = ($opts['tree'] ?? '') === 'final';
$out = $opts['out'] ?? __DIR__.'/../facts';
@mkdir($out, 0777, true);

$inventory = [];
foreach (array_slice(file(__DIR__.'/../../P04-design/facts/inventory-final.tsv', FILE_IGNORE_NEW_LINES), 1) as $row) {
    $c = explode("\t", $row);
    $inventory[$c[7]] = $c[0];
}

/** @return list<string> */
function phpFiles(string $root, string $dir, string $pattern): array
{
    $files = [];
    if (! is_dir($root.'/'.$dir)) {
        return [];
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $p = substr($f->getPathname(), strlen($root) + 1);
        if (str_ends_with($p, '.php') && preg_match($pattern, $p) === 1) {
            $files[] = $p;
        }
    }
    sort($files);

    return $files;
}

$src = phpFiles($root, 'packages', '#^packages/[^/]+/src/#');
$tests = phpFiles($root, 'tests', '#^tests/#');
$migrations = phpFiles($root, 'packages', '#^packages/[^/]+/database/migrations/#');

$discriminator = $final ? 'space' : 'panel';
// Actor columns of 0.5 (before P03.4 glossary renames). --tree=final: add the renamed names from tests/Golden/rename-map.json `columns`.
$actorColumns = ['user_id', 'sender_id', 'created_by', 'pinned_by', 'actor_namespace', 'actor_id', 'member_id', 'flagger_member_id', 'resolved_by_member_id', 'accepted_by_member_id', 'author_id'];
if ($final && is_file($root.'/tests/Golden/rename-map.json')) {
    $map = json_decode((string) file_get_contents($root.'/tests/Golden/rename-map.json'), true);
    foreach ($map['columns'] ?? [] as $old => $new) {
        if (in_array($old, $actorColumns, true)) {
            $actorColumns[] = $new;
        }
    }
    $actorColumns = array_values(array_unique($actorColumns));
}
$legacy = [
    'PanelTablesBuilder', 'SpaceTablesBuilder', 'ChatomSchema', 'PanelMigrationGenerator', 'SpaceMigrationGenerator', 'PanelMigrationsCommand',
    'SpaceMigrationsCommand', 'AttachmentLifecycleSchema', 'AttachmentStagingSchema', 'IdStrategyResolver', 'Uuid7Ids', 'UlidIds', 'AutoIncrementIds',
    'Contracts\\IdStrategy', 'ForumTables', 'ForumVoteTables', 'ForumReadStateTables', 'ForumModerationTables', 'ForumTrustTables', 'ForumSearchTables',
    'ForumIntegritySchema', 'ForumSchemaConnection', 'PollTables', 'PollIntegritySchema', 'PanelSchemaContributor', 'SpaceSchemaContributor',
    'AttachmentPanelSchema', 'AttachmentSpaceSchema', 'WebhookPanelSchema', 'WebhookSpaceSchema', 'WebhookTables', 'AttachmentTables',
    'receiptKeyConstraint', 'expectedTables', 'operationalIndexes', 'createExtensionTable', 'defineExtensionTable', 'loadMigrationsFrom',
    'chatom:panel:migrations', 'chatom:space:migrations',
];

$rows = ['discriminator' => [], 'actor' => [], 'legacy' => [], 'table' => []];
$item = static fn (string $path, string $kind): string => match (true) {
    str_starts_with($path, 'tests/') => 'P07.3/P07.4 (tests)',
    preg_match('#^packages/(core)/#', $path) === 1 => 'P07.3',
    default => 'P07.4',
};

foreach ([...$src, ...$tests, ...$migrations] as $path) {
    $lines = file($root.'/'.$path, FILE_IGNORE_NEW_LINES);
    $package = str_starts_with($path, 'packages/') ? explode('/', $path)[1] : 'tests';
    $name = $final ? '(tree=final)' : ($inventory[$path] ?? (str_starts_with($path, 'packages/') && str_contains($path, '/src/') ? '?' : '-'));

    foreach ($lines as $i => $line) {
        $n = $i + 1;
        $trim = ltrim($line);
        if (str_starts_with($trim, '*') || str_starts_with($trim, '//') || str_starts_with($trim, '/*')) {
            continue;
        }

        // Discriminator column: reads, filters, writes, stamping.
        if (preg_match_all("/(getAttribute\\('{$discriminator}'\\)|->where\\('{$discriminator}'|'{$discriminator}(?:_id)?'\\s*=>|\\['{$discriminator}(?:_id)?'\\]|->{$discriminator}\\b(?!\\())/", $line, $m) > 0) {
            foreach ($m[1] as $hit) {
                $kind = match (true) {
                    str_starts_with($hit, 'getAttribute') => 'read-attribute',
                    str_starts_with($hit, '->where') => 'filter',
                    str_contains($hit, '=>') => 'write-or-array-key',
                    str_starts_with($hit, '[') => 'array-read',
                    preg_match("/\\$(channel|message|model|row|record|endpoint|reaction|pin|member|attachment|mention|extension|child|state|existing|original|target|parent)\\w*->{$discriminator}\\b/i", $line) === 1 => 'property-read-row',
                    default => 'property-read-other',
                };
                $rows['discriminator'][] = [$path, $n, $package, $name, $kind, trim($line), $item($path, $kind)];
            }
        }

        foreach ($actorColumns as $column) {
            if (preg_match_all("/(['\"]){$column}\\1|->{$column}\\b/", $line, $m) === 0) {
                continue;
            }
            $kind = match (true) {
                preg_match("/['\"]{$column}['\"]\\s*=>/", $line) === 1 => 'array-key',
                preg_match("/(where|whereIn|orWhere|whereNot|orderBy|groupBy|pluck|select|value|firstWhere|unique|index|foreign)\\w*\\(\\s*\\[?\\s*['\"][^'\"]*{$column}/", $line) === 1 => 'query',
                preg_match("/->{$column}\\b/", $line) === 1 => 'property',
                default => 'string',
            };
            $rows['actor'][] = [$path, $n, $package, $name, $kind, $column, $item($path, $kind)];
        }

        foreach ($legacy as $symbol) {
            if (str_contains($line, $symbol)) {
                $rows['legacy'][] = [$path, $n, $package, $name, 'legacy-schema', $symbol, $item($path, 'legacy')];
            }
        }

        if (preg_match('/\b(\w+)::TABLE\b/', $line, $m) === 1 && ! str_contains($line, 'const TABLE')) {
            $rows['table'][] = [$path, $n, $package, $name, 'table-constant', $m[1], $item($path, 'table')];
        }
    }
}

$header = "path\tline\tpackage\tfinal_name\tkind\tdetail\titem\n";
$files = ['discriminator' => 'discriminator-sites.tsv', 'actor' => 'actor-column-sites.tsv', 'legacy' => 'legacy-schema-refs.tsv', 'table' => 'table-constant-sites.tsv'];
$summary = ['tree' => $final ? 'final' : 'design(pre-P02, projected)', 'discriminator_column' => $discriminator];
foreach ($files as $key => $file) {
    $body = implode('', array_map(static fn (array $r): string => implode("\t", array_map(static fn ($v): string => str_replace(["\t", "\n"], ' ', (string) $v), $r))."\n", $rows[$key]));
    file_put_contents("{$out}/{$file}", $header.$body);
    $bySrc = count(array_filter($rows[$key], static fn (array $r): bool => ! str_starts_with($r[0], 'tests/')));
    $kinds = array_count_values(array_column($rows[$key], 4));
    ksort($kinds);
    $summary[$key] = ['rows' => count($rows[$key]), 'src_rows' => $bySrc, 'test_rows' => count($rows[$key]) - $bySrc, 'files' => count(array_unique(array_column($rows[$key], 0))), 'kinds' => $kinds];
}
$summary['unprojected_src_files'] = count(array_unique(array_column(array_filter(array_merge(...array_values($rows)), static fn (array $r): bool => $r[3] === '?'), 0)));
file_put_contents("{$out}/summary.json", json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
echo json_encode($summary, JSON_UNESCAPED_SLASHES), "\n";
