<?php

declare(strict_types=1);
use Chatom\Bench\Direct\ProfileCatalog;

/** `php bench/bin/profiles.php list [direct|http]` prints catalog ids in order; `stops <id>` prints the services a profile stops. */
require __DIR__.'/../../vendor/autoload.php';

$catalog = ProfileCatalog::load();

if (($argv[1] ?? '') === 'stops') {
    echo implode(' ', $catalog->entry($argv[2] ?? '')['stops'] ?? []), "\n";
    exit(0);
}

foreach ($catalog->all($argv[2] ?? null) as $entry) {
    echo $entry['id'], "\n";
}
