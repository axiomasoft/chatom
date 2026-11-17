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
        __DIR__.'/packages/attachments/src',
        __DIR__.'/packages/attachments/config',
        __DIR__.'/packages/attachments/database',
        __DIR__.'/packages/attachments/routes',
        __DIR__.'/packages/forum/src',
        __DIR__.'/packages/forum/config',
        __DIR__.'/packages/forum/routes',
        __DIR__.'/packages/poll/src',
        __DIR__.'/packages/poll/database',
        __DIR__.'/packages/voice-message/src',
        __DIR__.'/packages/voice-message/config',
        __DIR__.'/packages/webhooks/src',
        __DIR__.'/packages/webhooks/config',
        __DIR__.'/packages/webhooks/database',
        __DIR__.'/packages/testkit/src',
    ]);
    $rectorConfig->skip([
        __DIR__.'/packages/core/src/aliases.php',
    ]);
};
