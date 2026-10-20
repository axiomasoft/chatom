<?php

declare(strict_types=1);

use Chatom\Operations\Internal\Pipeline\CoreOperations;
use Chatom\Operations\Internal\Pipeline\PipelineCompiler;
use Chatom\Operations\Pipeline\CoreStages;
use Chatom\Tests\Arch\Support\OwnersCatalogue;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

pest()->group('database-free');

/** @return list<array{operation: string, id: string, phase: string}> */
function compiledCoreAnchors(): array
{
    $pipelines = (new PipelineCompiler)->compile(CoreOperations::definitions(), [], []);
    $anchors = [];

    foreach ($pipelines->pipelines as $pipeline) {
        foreach ($pipeline->stages as $stage) {
            if (in_array($stage->id, CoreStages::all(), true)) {
                $anchors[] = ['operation' => $pipeline->operation, 'id' => $stage->id, 'phase' => $stage->phase->value];
            }
        }
    }

    usort($anchors, static fn (array $a, array $b): int => [$a['operation'], $a['id'], $a['phase']] <=> [$b['operation'], $b['id'], $b['phase']]);

    return $anchors;
}

/** @return list<string> */
function literalCoreAnchors(string $source): array
{
    $nodes = (new ParserFactory)->createForHostVersion()->parse($source) ?? [];
    $calls = (new NodeFinder)->findInstanceOf($nodes, MethodCall::class);
    $anchors = [];

    foreach ($calls as $call) {
        if (! $call->name instanceof Identifier || ! in_array($call->name->name, ['after', 'before'], true)) {
            continue;
        }

        foreach ($call->getArgs() as $argument) {
            if ($argument->value instanceof String_ && str_starts_with($argument->value->value, 'core.')) {
                $anchors[] = $argument->value->getStartLine().':'.$argument->value->value;
            }
        }
    }

    return $anchors;
}

it('freezes every public anchor in every core operation and phase', function (): void {
    $snapshot = json_decode((string) file_get_contents(__DIR__.'/__snapshots__/core-stages.json'), true, flags: JSON_THROW_ON_ERROR);

    expect(compiledCoreAnchors())->toBe($snapshot);
});

it('lists every public constant exactly once and finds it in the compiled core pipelines', function (): void {
    $constants = array_values((new ReflectionClass(CoreStages::class))->getConstants(ReflectionClassConstant::IS_PUBLIC));
    sort($constants);

    expect(CoreStages::all())->not->toBeEmpty()
        ->toBe($constants)
        ->toBe(array_values(array_unique(CoreStages::all())))
        ->and(array_values(array_diff(CoreStages::all(), array_column(compiledCoreAnchors(), 'id'))))->toBe([]);
});

it('uses constants for core anchors throughout first-party source including broadcasting, testkit and examples', function (): void {
    $root = dirname(__DIR__, 2);
    $roots = [...array_values(OwnersCatalogue::fromRoot($root)->sourceRoots()), ...glob($root.'/examples/*/src', GLOB_ONLYDIR) ?: []];
    $violations = [];

    foreach ($roots as $sourceRoot) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($sourceRoot, FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            foreach (literalCoreAnchors((string) file_get_contents($file->getPathname())) as $anchor) {
                $violations[] = substr($file->getPathname(), strlen($root) + 1).':'.$anchor;
            }
        }
    }

    sort($violations);

    expect($violations)->toBe([]);
});

it('detects quoted core anchors in every argument across comments and line breaks', function (): void {
    $source = <<<'PHP'
<?php
$stage->after('plugin.first', /* anchor */
    'core.dispatch-events')->before("core.notify-offline");
// $stage->after('core.comment');
$stage->after(CoreStages::DISPATCH_EVENTS)->before('plugin.last');
PHP;

    expect(literalCoreAnchors($source))->toBe(['3:core.notify-offline', '3:core.dispatch-events']);
});
