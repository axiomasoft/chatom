<?php

declare(strict_types=1);

use Rector\CodeQuality\Rector\ClassMethod\LocallyCalledStaticMethodToNonStaticRector;
use Rector\CodeQuality\Rector\Concat\DirnameDirConcatStringToDirectStringPathRector;
use Rector\Config\RectorConfig;
use Rector\Php81\Rector\Property\ReadOnlyPropertyRector;
use Rector\Php82\Rector\Class_\ReadOnlyClassRector;
use Rector\Php83\Rector\Class_\ReadOnlyAnonymousClassRector;
use Rector\Renaming\Rector\PropertyFetch\RenamePropertyRector;
use Rector\TypeDeclaration\Rector\ClassMethod\NumericReturnTypeFromStrictReturnsRector;
use RectorLaravel\Rector\ArrayDimFetch\ServerVariableToRequestFacadeRector;
use RectorLaravel\Rector\ClassMethod\MakeModelAttributesAndScopesProtectedRector;
use RectorLaravel\Rector\ClassMethod\ScopeNamedClassMethodToScopeAttributedClassMethodRector;
use RectorLaravel\Set\LaravelLevelSetList;
use RectorLaravel\Set\LaravelSetList;

$sourcePaths = array_values(array_filter(glob(__DIR__.'/packages/*/src') ?: [], 'is_dir'));
$sourcePaths[] = __DIR__.'/bench/src';
$sourcePaths[] = __DIR__.'/bench/bin';

return RectorConfig::configure()
    ->withoutParallel()
    ->withPaths($sourcePaths)
    ->withPhpSets(php84: true)
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        typeDeclarations: true,
        earlyReturn: true,
    )
    ->withSets([
        LaravelLevelSetList::UP_TO_LARAVEL_120,
        LaravelSetList::LARAVEL_CODE_QUALITY,
        LaravelSetList::LARAVEL_COLLECTION,
    ])
    ->withSkip([
        '*/stubs/*',
        // Consumers may override Eloquent's untyped destroy(); adding int would break their native signatures.
        NumericReturnTypeFromStrictReturnsRector::class => [
            __DIR__.'/packages/core/src/Spaces/Models/Concerns/ResolvesConfiguredModel.php',
        ],
        // PluginManifest::resourceRoot rejects '..' segments: `dirname(__DIR__).'/resources'` must not become `__DIR__.'/../resources'`.
        DirnameDirConcatStringToDirectStringPathRector::class,
        ReadOnlyClassRector::class,
        ReadOnlyPropertyRector::class,
        ReadOnlyAnonymousClassRector::class,
        RenamePropertyRector::class,
        LocallyCalledStaticMethodToNonStaticRector::class,
        ScopeNamedClassMethodToScopeAttributedClassMethodRector::class,
        MakeModelAttributesAndScopesProtectedRector::class,
        ServerVariableToRequestFacadeRector::class,
        __DIR__.'/tests/Arch/fixtures/api',
        __DIR__.'/tests/Arch/fixtures/config',
        __DIR__.'/tests/Arch/fixtures/savepoint',
        __DIR__.'/tests/Arch/fixtures/schema-json',
    ]);
