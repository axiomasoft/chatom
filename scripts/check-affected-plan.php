<?php

declare(strict_types=1);

$paths = array_filter(explode("\0", stream_get_contents(STDIN)));
$manifests = [];
$names = [];
foreach (glob('packages/*/composer.json') as $file) {
    $package = basename(dirname($file));
    $manifests[$package] = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    $names[$manifests[$package]['name']] = $package;
}
$affected = [];
$root = $clients = $docs = false;
foreach ($paths as $path) {
    if (preg_match('#^packages/([^/]+)/#', $path, $match)) {
        $affected[$match[1]] = true;
        $root = true;
    }

    if (str_starts_with($path, 'tests/') || in_array($path, ['composer.json', 'phpunit.xml'], true)) {
        $root = true;
    }
    $clients = $clients || preg_match('#^packages/[^/]+/(js/|package\.json$)#', $path) === 1
        || str_starts_with($path, 'apps/playground/')
        || in_array($path, ['package.json', 'pnpm-workspace.yaml', 'pnpm-lock.yaml', 'scripts/check-clients.sh', 'scripts/finalize-js-types.mjs', 'scripts/generate-wire-types.mjs', 'scripts/validate-asyncapi.mjs'], true);
    $docs = $docs || str_starts_with($path, 'docs/');
}
do {
    $before = count($affected);
    foreach ($manifests as $package => $manifest) {
        foreach (array_keys($manifest['require'] ?? []) as $dependency) {
            if (isset($names[$dependency], $affected[$names[$dependency]])) {
                $affected[$package] = true;
            }
        }
    }
} while (count($affected) > $before);
ksort($affected);
foreach (array_keys($affected) as $package) {
    if (isset($manifests[$package]['scripts']['test'])) {
        echo 'composer --working-dir='.escapeshellarg('packages/'.$package)." test\n";
    }
}

if ($root) {
    echo "composer test\n";
}

if ($clients) {
    echo "bash scripts/check-clients.sh\n";
}

if ($docs) {
    echo "php scripts/docs-claim-gate.php\nphp scripts/support-matrix-gate.php\n";
}
echo "composer analyse\nphp -d memory_limit=1G vendor/bin/pest tests/Arch\nphp scripts/phpstan-baseline-guard.php\n";
