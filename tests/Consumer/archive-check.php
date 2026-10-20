<?php

declare(strict_types=1);

/**
 * What the packed `axiomasoft/chatom` archive must hold (O3.5, G9), checked on the zip itself rather than on the
 * monorepo: every source and resource root the owners catalogue declares for core and each module (docs and js
 * aside, they do not ship), no test, JS source, vendor or node_modules directory, and a manifest whose `require`
 * names none of the dependencies only a companion needs and preserves the core manifest's suggestions. Prints one line per check;
 * `php archive-check.php <archive.zip> <repository>`.
 */
$archive = $argv[1] ?? '';
$repository = $argv[2] ?? '';

if ($archive === '' || $repository === '' || ! is_file($archive)) {
    fwrite(STDERR, "usage: archive-check.php <archive.zip> <repository>\n");
    exit(2);
}

/** Optional drivers and companion dependencies must not become core runtime requirements. */
const MODULE_ONLY_DEPENDENCIES = ['ext-curl', 'ext-fileinfo', 'ext-ctype', 'symfony/process', 'illuminate/redis', 'predis/predis', 'ext-redis'];

$zip = new ZipArchive;

if ($zip->open($archive) !== true) {
    fwrite(STDERR, "archive-check: cannot open {$archive}\n");
    exit(1);
}
$entries = [];
for ($index = 0; $index < $zip->numFiles; $index++) {
    $name = $zip->getNameIndex($index);

    if (is_string($name) && ! str_ends_with($name, '/')) {
        $entries[] = $name;
    }
}

$problems = [];
$catalogue = json_decode((string) file_get_contents($repository.'/packages/core/composer.json'), true, flags: JSON_THROW_ON_ERROR);
$roots = [];

foreach (['core' => $catalogue['extra']['chatom']['owns'] ?? [], ...($catalogue['extra']['chatom']['owners'] ?? [])] as $owner => $declarations) {
    foreach ($declarations['paths'] ?? [] as $path) {
        if (! str_starts_with($path, 'packages/core/') || preg_match('#/(docs|js)$#', $path) === 1) {
            continue;
        }
        $roots[$owner][] = substr($path, strlen('packages/core/'));
    }
}

foreach ($roots as $owner => $paths) {
    foreach ($paths as $path) {
        $shipped = array_filter($entries, static fn (string $entry): bool => str_starts_with($entry, $path.'/'));

        if ($shipped === []) {
            $problems[] = "{$owner}: declared root {$path} is missing from the archive";
        }
    }
}

// Migrations are found by basename, so each one must ship (Laravel Migrator); compare with the repository tree.
foreach ($roots as $owner => $paths) {
    foreach ($paths as $path) {
        $directory = $repository.'/packages/core/'.$path.'/migrations';

        foreach (is_dir($directory) ? (glob($directory.'/*.php') ?: []) : [] as $migration) {
            $entry = $path.'/migrations/'.basename($migration);

            if (! in_array($entry, $entries, true)) {
                $problems[] = "{$owner}: migration {$entry} is missing from the archive";
            }
        }
    }
}

$forbidden = array_filter($entries, static fn (string $entry): bool => preg_match('#^(tests|js|vendor|node_modules|dist|var)/|^modules/[^/]+/(tests|js)/|(^|/)node_modules/|^(phpunit\.xml|testbench\.yaml|package\.json|composer\.lock|infection\.json5|vite[^/]*\.ts|tsconfig[^/]*\.json|composer-dependency-analyser\.php|\.roave-backward-compatibility-check\.xml)$#', $entry) === 1);
foreach (array_slice(array_values($forbidden), 0, 20) as $entry) {
    $problems[] = "archive ships a development file: {$entry}";
}

$manifest = $zip->getFromName('composer.json');
$manifest = is_string($manifest) ? json_decode($manifest, true, flags: JSON_THROW_ON_ERROR) : null;

if (! is_array($manifest)) {
    $problems[] = 'archive has no composer.json';
} else {
    foreach (MODULE_ONLY_DEPENDENCIES as $dependency) {
        if (isset($manifest['require'][$dependency])) {
            $problems[] = "composer.json requires {$dependency}, which only an optional driver or companion needs";
        }
    }

    foreach (array_keys($catalogue['suggest'] ?? []) as $suggested) {
        if (! isset($manifest['suggest'][$suggested])) {
            $problems[] = "composer.json does not suggest {$suggested}";
        }
    }
}
$zip->close();

if ($problems !== []) {
    fwrite(STDERR, 'archive-check: '.count($problems).' problem(s) in '.basename($archive).":\n - ".implode("\n - ", $problems)."\n");
    exit(1);
}

$owners = array_keys($roots);
sort($owners);
fwrite(STDOUT, 'archive-check: ok files='.count($entries).' owners='.implode(',', $owners)."\n");
