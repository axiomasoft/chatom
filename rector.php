<?php

declare(strict_types=1);

use Rector\CodeQuality\Rector\ClassMethod\LocallyCalledStaticMethodToNonStaticRector;
use Rector\CodeQuality\Rector\Concat\DirnameDirConcatStringToDirectStringPathRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\If_\RemoveDeadIfBlockRector;
use Rector\Php55\Rector\String_\StringClassNameToClassConstantRector;
use Rector\Php81\Rector\Property\ReadOnlyPropertyRector;
use Rector\Php82\Rector\Class_\ReadOnlyClassRector;
use Rector\Php83\Rector\Class_\ReadOnlyAnonymousClassRector;
use Rector\Renaming\Rector\PropertyFetch\RenamePropertyRector;
use Rector\TypeDeclaration\Rector\ClassMethod\NumericReturnTypeFromStrictReturnsRector;
use RectorLaravel\Rector\ArrayDimFetch\ServerVariableToRequestFacadeRector;
use RectorLaravel\Rector\ClassMethod\MakeModelAttributesAndScopesProtectedRector;
use RectorLaravel\Rector\ClassMethod\ScopeNamedClassMethodToScopeAttributedClassMethodRector;
use RectorLaravel\Rector\FuncCall\UnlinkFuncCallToFileFacadeDeleteRector;
use RectorLaravel\Set\LaravelLevelSetList;
use RectorLaravel\Set\LaravelSetList;

$sourcePaths = array_values(array_filter([...(glob(__DIR__.'/packages/*/src') ?: []), ...(glob(__DIR__.'/packages/core/modules/*/src') ?: [])], 'is_dir'));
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
        // The module provider keeps its explicit `if (! $this->active) { return; }` guard: the next statements are added per module.
        RemoveDeadIfBlockRector::class => [__DIR__.'/packages/poll/src/PollServiceProvider.php'],
        // Cache/bootstrap and subprocess cleanup also run without a Laravel application.
        // File::delete() requires a facade root and suppresses native unlink failures.
        UnlinkFuncCallToFileFacadeDeleteRector::class,
        // The testkit names module providers by string: the package must not import classes of modules that are not installed.
        StringClassNameToClassConstantRector::class => [__DIR__.'/packages/testkit/src/PackageTestCase.php'],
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
