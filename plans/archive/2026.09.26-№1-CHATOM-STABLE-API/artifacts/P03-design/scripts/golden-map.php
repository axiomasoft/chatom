<?php

declare(strict_types=1);

/**
 * Derives tests/Golden/rename-map.json entries (schema chatom-golden-rename-map/v1, P01.5)
 * from P03 rename rules, so golden expectations change only through the map
 * (`php scripts/golden.php apply-map` then `check-map`). Run from the repository root:
 *
 *   php <this> --ids=S01,S02 [--dry]      # merge entries into tests/Golden/rename-map.json
 *
 * Every JSON object key, string value and golden file-name segment that a rule would
 * rewrite becomes one entry: object keys → keys; `table_name`/`tablename` values →
 * tables; `column_name` values and columns inside `indexdef` → columns; `rest/<route>.*`
 * file names → routes; `events/<type>.json` file names → event_types; other strings → values.
 * Existing entries are kept; the output is key-sorted (deterministic).
 */

$root = getcwd();
$plan = $root.'/plans/2026.09.26-№1-CHATOM-STABLE-API';
$rulesFile = getenv('P03_RULES') ?: $plan.'/artifacts/P03/rename-rules.csv';

$src = (string) file_get_contents(__DIR__.'/rename-terms.php');
$start = (int) strpos($src, 'function words(');
eval(substr($src, $start, (int) strpos($src, 'function inScope(') - $start));

$ids = null;
$dry = false;
foreach (array_slice($argv, 1) as $a) {
    if (str_starts_with($a, '--ids=')) {
        $ids = substr($a, 6);
    }
    $dry = $dry || $a === '--dry';
}
if ($ids === null) {
    fwrite(STDERR, "usage: golden-map.php --ids=a,b [--dry]\n");
    exit(2);
}
$rules = loadRules($rulesFile, $ids);
$rename = static function (string $s) use ($rules): string {
    foreach ($rules as $r) {
        foreach (patterns($r) as $re => $to) {
            $s = (string) preg_replace($re, $r['match'] === 'regex' ? $to : addcslashes($to, '\\$'), $s);
        }
    }

    return $s;
};

$mapPath = $root.'/tests/Golden/rename-map.json';
$map = is_file($mapPath) ? json_decode((string) file_get_contents($mapPath), true, 512, JSON_THROW_ON_ERROR)
    : ['schema' => 'chatom-golden-rename-map/v1', 'keys' => [], 'values' => [], 'tables' => [], 'columns' => [], 'routes' => [], 'event_types' => []];
$add = static function (string $kind, string $from) use (&$map, $rename): void {
    $to = $rename($from);
    if ($to !== $from) {
        $map[$kind][$from] = $to;
    }
};

$walk = static function (mixed $node, ?string $parentKey) use (&$walk, $add): void {
    if (! is_array($node)) {
        if (is_string($node)) {
            match ($parentKey) {
                'table_name', 'tablename' => $add('tables', $node),
                'column_name' => $add('columns', $node),
                'indexdef' => (static function () use ($node, $add): void {
                    preg_match_all('/\(([^)]*)\)/', $node, $m);
                    foreach ($m[1] as $cols) {
                        foreach (array_map('trim', explode(',', $cols)) as $col) {
                            $add('columns', trim($col, '"'));
                        }
                    }
                })(),
                default => $add('values', $node),
            };
        }

        return;
    }
    foreach ($node as $k => $v) {
        if (is_string($k)) {
            $add('keys', $k);
        }
        $walk($v, is_string($k) ? $k : $parentKey);
    }
};

$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/tests/Golden', FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    $path = $file->getPathname();
    if (! str_ends_with($path, '.json') || $path === $mapPath) {
        continue;
    }
    $rel = substr($path, strlen($root.'/tests/Golden/'));
    if (preg_match('#^rest/([^/]+?)\.[^./]+\.json$#', $rel, $m)) {
        $add('routes', $m[1]);
    } elseif (preg_match('#^events/([^/]+)\.json$#', $rel, $m)) {
        $add('event_types', $m[1]);
    }
    $walk(json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR), null);
}

$n = 0;
foreach (['keys', 'values', 'tables', 'columns', 'routes', 'event_types'] as $kind) {
    ksort($map[$kind]);
    $n += count($map[$kind]);
    $map[$kind] = $map[$kind] === [] ? new stdClass : $map[$kind]; // JSON object, never []
}
$json = json_encode($map, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
if ($dry) {
    fwrite(STDOUT, $json);
} else {
    file_put_contents($mapPath, $json);
}
fwrite(STDERR, "rename-map entries: {$n}\n");
