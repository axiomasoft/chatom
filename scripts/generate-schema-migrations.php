<?php

// Goes to scripts/generate-schema-migrations.php. Writes the thin migration files of the DEFAULT space into
// the package that owns each schema component; --check exits 1 when a file is missing, stale or orphaned.
//
//   php scripts/generate-schema-migrations.php [--check]
//
// Output per package: "<package>: N files (written|ok)" and a final "total: N files". A component that does not apply to
// the default space (forum) gets no files here — chatom:schema:sync writes them into the application.

declare(strict_types=1);

use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Schema\Internal\Services\SchemaMigrationFiles;
use Chatom\Tests\Arch\Support\OwnersCatalogue;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../vendor/autoload.php';

$root = dirname(__DIR__);
$check = in_array('--check', $argv, true);

$catalogue = OwnersCatalogue::fromRoot($root);
$app = (require __DIR__.'/all-modules-application.php')($catalogue->providers());
$app->make(Kernel::class)->bootstrap();
$compiled = $app->make(RuntimeDefinitions::class)->compiledSchema;
$databases = $catalogue->directories('database');
$packages = array_fill_keys(array_keys($databases), []);
$componentOwners = [];

foreach ($catalogue->declarations() as $owner => $categories) {
    foreach ($categories['schema-components'] as $component) {
        if (isset($componentOwners[$component])) {
            throw new RuntimeException("Schema component [{$component}] has multiple owners.");
        }

        $componentOwners[$component] = $owner;
    }
}

$registered = array_keys($compiled->components);
$catalogued = array_keys($componentOwners);
sort($registered);
sort($catalogued);

if ($registered !== $catalogued) {
    throw new RuntimeException('Compiled schema components differ from the ownership catalogue.');
}

foreach ($compiled->plan('default') as $step) {
    $package = $componentOwners[$step->component];
    $dir = ($databases[$package] ?? throw new RuntimeException("Owner [{$package}] declares no database path.")).'/migrations';
    $packages[$package]["{$dir}/{$step->migration}.php"] = SchemaMigrationFiles::render($step);
}

$failed = false;
$total = 0;

foreach ($packages as $package => $expected) {
    $dir = $databases[$package].'/migrations';
    $present = glob("{$dir}/*_chatom_default_*.php") ?: [];
    $stale = array_diff($present, array_keys($expected));
    $changed = 0;

    foreach ($expected as $path => $content) {
        if (is_file($path) && file_get_contents($path) === $content) {
            continue;
        }

        $changed++;

        if (! $check) {
            @mkdir($dir, 0777, true);
            file_put_contents($path, $content);
        }
    }

    foreach ($stale as $path) {
        echo "stale: {$path}\n";
    }

    $failed = $failed || ($check && ($changed > 0 || $stale !== []));
    $total += count($expected);
    echo "{$package}: ".count($expected).' files ('.($changed === 0 ? 'ok' : ($check ? "{$changed} out of date" : "{$changed} written")).")\n";
}

echo "total: {$total} files\n";
exit($failed ? 1 : 0);
