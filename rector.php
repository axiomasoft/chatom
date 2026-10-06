<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withoutParallel()
    ->withPaths([
        __DIR__.'/packages/core/src',
        __DIR__.'/bench/src',
        __DIR__.'/bench/bin',
    ])
    ->withPhpSets()
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        typeDeclarations: true,
        earlyReturn: true,
    )
    ->withSkip([
        '*/stubs/*',
        __DIR__.'/tests/Arch/fixtures/api',
        __DIR__.'/tests/Arch/fixtures/config',
        __DIR__.'/tests/Arch/fixtures/savepoint',
        __DIR__.'/tests/Arch/fixtures/schema-json',
    ]);
