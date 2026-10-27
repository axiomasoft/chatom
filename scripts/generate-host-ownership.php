<?php

declare(strict_types=1);

/** Generate runtime host-compatibility metadata from declared package ownership, never from a plan. */
require_once dirname(__DIR__).'/vendor/autoload.php';

use Chatom\Tests\Arch\Support\OwnersCatalogue;

$catalogue = OwnersCatalogue::fromRoot(dirname(__DIR__));
$ids = ['core'];
foreach ($catalogue->owners() as $owner) {
    array_push($ids, ...$catalogue->category($owner, 'plugin-ids'));
}
$ids = array_values(array_unique($ids));
sort($ids, SORT_STRING);
$packages = [];
foreach ($catalogue->composerManifests() as $manifest) {
    $packages[] = json_decode((string) file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR)['name'];
}
$packages = array_values(array_unique($packages));
sort($packages, SORT_STRING);
$path = dirname(__DIR__).'/packages/core/resources/ownership/first-party-owners.json';

if (! is_dir(dirname($path))) {
    mkdir(dirname($path), 0755, true);
}
file_put_contents($path, json_encode(['schema' => 'chatom-first-party-owners/v1', 'plugin_ids' => $ids, 'composer_packages' => $packages], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
echo "Generated runtime first-party owner catalogue.\n";
