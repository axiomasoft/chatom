<?php

declare(strict_types=1);

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

/**
 * Runtime code reads configuration only through compiled typed settings (research/02 §9). Baseline is shrink-only
 * until P05.3 empties it; then the baseline file and its update mode are deleted.
 */
function noRuntimeConfigViolations(string $root, array $allowed): array
{
    $parser = (new ParserFactory)->createForHostVersion();
    $finder = new NodeFinder;
    $out = [];
    foreach (glob($root.'/packages/*/src', GLOB_ONLYDIR) ?: [] as $src) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $rel = ltrim(substr($file->getPathname(), strlen($root)), '/');

            if (in_array($rel, $allowed, true)) {
                continue;
            }
            $ast = $parser->parse((string) file_get_contents($file->getPathname())) ?? [];
            (new NodeTraverser(new NameResolver))->traverse($ast);
            $allowedRanges = [];
            foreach ($finder->findInstanceOf($ast, Node\Stmt\Class_::class) as $class) {
                if ($class->extends !== null && is_a($class->extends->toString(), 'Illuminate\Support\ServiceProvider', true)) {
                    foreach ($class->getMethods() as $m) {
                        if ($m->name->toString() === 'register') {
                            $allowedRanges[] = [$m->getStartLine(), $m->getEndLine()];
                        }
                    }
                }
            }
            $inAllowed = static fn (Node $n): bool => array_filter($allowedRanges, static fn (array $r): bool => $n->getStartLine() >= $r[0] && $n->getEndLine() <= $r[1]) !== [];
            foreach ($finder->find($ast, static fn (Node $n): bool => true) as $n) {
                $rule = match (true) {
                    $n instanceof Node\Expr\FuncCall && $n->name instanceof Node\Name && strtolower($n->name->toString()) === 'config' => 'C1',
                    $n instanceof Node\Expr\StaticCall && $n->class instanceof Node\Name && $n->class->toString() === 'Illuminate\Support\Facades\Config' => 'C2',
                    $n instanceof Node\Expr\MethodCall && $n->var instanceof Node\Expr\ArrayDimFetch && $n->var->dim instanceof Node\Scalar\String_ && $n->var->dim->value === 'config' => 'C3',
                    ($n instanceof Node\Expr\FuncCall || $n instanceof Node\Expr\MethodCall || $n instanceof Node\Expr\StaticCall)
                        && ($n->args[0] ?? null) instanceof Node\Arg && $n->args[0]->value instanceof Node\Scalar\String_ && $n->args[0]->value->value === 'config'
                        && (($n instanceof Node\Expr\FuncCall && $n->name instanceof Node\Name && strtolower($n->name->toString()) === 'app')
                            || (! $n instanceof Node\Expr\FuncCall && $n->name instanceof Node\Identifier && in_array($n->name->toString(), ['make', 'get'], true))) => 'C4',
                    ($n instanceof Node\Param || $n instanceof Node\Stmt\Property) && $n->type instanceof Node\Name
                        && in_array($n->type->toString(), ['Illuminate\Contracts\Config\Repository', 'Illuminate\Config\Repository'], true) => 'C5',
                    default => null,
                };

                if ($rule !== null && ! $inAllowed($n)) {
                    $out[] = sprintf('%s:%d %s', $rel, $n->getStartLine(), $rule);
                }
            }
        }
    }
    sort($out);

    return array_values(array_unique($out));
}

const NO_RUNTIME_CONFIG_ALLOWED = [
    'packages/core/src/Configuration/Internal/Services/DefinitionsLoader.php', // the single raw-config reader
    'packages/core/src/Configuration/Testing/ChatomConfig.php',                  // test-time writes
    'packages/core/src/Plugins/LegacyRegistration.php',                          // companion registration seam until PLAN3.P08
];

it('reads configuration only through compiled settings', function (): void {
    $baselineFile = __DIR__.'/no-runtime-config-baseline.json';
    $baseline = is_file($baselineFile) ? json_decode((string) file_get_contents($baselineFile), true) : [];
    $actual = noRuntimeConfigViolations(dirname(__DIR__, 2), NO_RUNTIME_CONFIG_ALLOWED);
    // Line numbers drift; the baseline is keyed by "<path> <rule>" with a count.
    $key = static fn (array $lines): array => array_count_values(array_map(static fn (string $l): string => preg_replace('/:\d+ /', ' ', $l), $lines));

    if (getenv('SEED_NO_RUNTIME_CONFIG_BASELINE') === '1' && ! is_file($baselineFile)) {
        file_put_contents($baselineFile, json_encode($key($actual), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        expect(true)->toBeTrue();

        return;
    }

    if (getenv('UPDATE_NO_RUNTIME_CONFIG_BASELINE') === '1') {
        $next = $key($actual);
        foreach ($next as $k => $n) {
            expect($n)->toBeLessThanOrEqual($baseline[$k] ?? 0, "baseline may only shrink: {$k}");
        }
        ksort($next);
        file_put_contents($baselineFile, json_encode($next, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    }
    $new = array_filter($key($actual), static fn (int $n, string $k): bool => $n > ($baseline[$k] ?? 0), ARRAY_FILTER_USE_BOTH);
    expect($new)->toBe([]);
});

it('detects every rule on the fixtures (negative control)', function (): void {
    $actual = noRuntimeConfigViolations(__DIR__.'/fixtures/config', []);
    expect(implode("\n", $actual)."\n")->toBe(file_get_contents(__DIR__.'/fixtures/config/expected.txt'));
});
