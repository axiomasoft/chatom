<?php

declare(strict_types=1);

use Packman\DevTools\Rector\PackmanRectorSet;
use Rector\Config\RectorConfig;

return static function (RectorConfig $rectorConfig): void {
    PackmanRectorSet::configure($rectorConfig);
    $rectorConfig->paths([
        __DIR__.'/packages/core/src',
        __DIR__.'/packages/core/config',
        __DIR__.'/packages/core/routes',
    ]);
    $rectorConfig->skip([
        __DIR__.'/packages/core/src/aliases.php',
    ]);
};
