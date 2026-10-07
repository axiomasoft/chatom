<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\TypeDeclaration\Rector\ClassMethod\NumericReturnTypeFromStrictReturnsRector;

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
        // Consumers may override Eloquent's untyped destroy(); adding int would break their native signatures.
        NumericReturnTypeFromStrictReturnsRector::class => [
            __DIR__.'/packages/core/src/Support/Models/Concerns/ResolvesConfiguredModel.php',
        ],
        __DIR__.'/tests/Arch/fixtures/api',
        __DIR__.'/tests/Arch/fixtures/config',
        __DIR__.'/tests/Arch/fixtures/savepoint',
        __DIR__.'/tests/Arch/fixtures/schema-json',
    ]);
