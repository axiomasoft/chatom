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

        if (str_starts_with($path, 'tests/Feature/Testkit/')) {
            $affected['testkit'] = true;
        } else {
            foreach ($manifests as $package => $manifest) {
                if (is_dir('packages/'.$package.'/src')) {
                    $affected[$package] = true;
                }
            }
        }
    }

    if ((str_starts_with($path, 'scripts/') && ! str_ends_with($path, '.mjs'))
        || str_starts_with($path, '.github/workflows/')
        || str_starts_with($path, 'phpstan.')
        || in_array($path, ['composer.lock', 'rector.php', 'pint.json'], true)) {
        $root = true;
        foreach ($manifests as $package => $manifest) {
            if (is_dir('packages/'.$package.'/src')) {
                $affected[$package] = true;
            }
        }
    }

    if (str_starts_with($path, 'bench/')) {
        $root = true;
    }
    $clients = $clients || preg_match('#^packages/[^/]+/(js/|package\.json$)#', $path) === 1
        || str_starts_with($path, 'apps/playground/')
        || str_starts_with($path, 'examples/acme-badge/js/')
        || str_starts_with($path, 'tests/Quality/')
        || str_ends_with($path, '.mjs') && str_starts_with($path, 'scripts/')
        || in_array($path, ['package.json', 'pnpm-workspace.yaml', 'pnpm-lock.yaml', 'knip.config.ts', 'eslint.config.js', 'scripts/check-clients.sh'], true);
    $docs = $docs || str_starts_with($path, 'docs/') || preg_match('#^packages/[^/]+/docs/#', $path) === 1;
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
$owners = array_values(array_filter(array_keys($affected), static fn (string $package): bool => is_dir('packages/'.$package.'/src')));

if ($owners !== []) {
    echo 'bash scripts/test-quality-packages.sh --packages='.escapeshellarg(implode(',', $owners))."\n";
}

if ($root) {
    echo "composer test\n";
    echo "composer quality:php\ncomposer test:api-manifest\ncomposer test:api-classification\ncomposer test:ownership\n";
}

if ($clients) {
    echo "bash scripts/check-clients.sh\n";
    echo "pnpm quality:js\n";
}

if ($docs) {
    echo "composer docs:check\nphp scripts/support-matrix-gate.php\n";
}

if ($root) {
    echo "php -d memory_limit=1G vendor/bin/pest tests/Arch\nphp scripts/phpstan-baseline-guard.php\n";
}

if ($owners === []) {
    echo "# Mutation: explicit empty PHP owner selection; PR runner verifies the base separately.\n";
}
