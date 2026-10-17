<?php

declare(strict_types=1);

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

/**
 * Runtime code reads configuration only through compiled typed settings. No baseline or update mode.
 */
function noRuntimeConfigViolations(string $root, array $allowed): array
{
    $parser = (new ParserFactory)->createForHostVersion();
    $finder = new NodeFinder;
    $out = [];
    foreach ([...glob($root.'/packages/*/src', GLOB_ONLYDIR) ?: [], ...glob($root.'/packages/core/modules/*/src', GLOB_ONLYDIR) ?: []] as $src) {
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
            $frameworkWrites = [];

            // Testkit bootstraps isolated framework resources, never product settings.
            // Permit only writes to app/database keys and the module list; raw reads still fail every rule.
            if (str_starts_with($rel, 'packages/testkit/src/')) {
                foreach ($finder->findInstanceOf($ast, Node\Expr\MethodCall::class) as $call) {
                    if (! $call->name instanceof Node\Identifier || ! in_array($call->name->toString(), ['set', 'offsetUnset'], true)) {
                        continue;
                    }
                    $key = $call->args[0]->value ?? null;
                    $literal = $key instanceof Node\Scalar\String_ ? $key->value : ($key instanceof Node\Scalar\InterpolatedString && ($key->parts[0] ?? null) instanceof Node\InterpolatedStringPart ? $key->parts[0]->value : null);
                    $repository = $call->var instanceof Node\Expr\FuncCall && $call->var->name instanceof Node\Name && strtolower($call->var->name->toString()) === 'config' && $call->var->args === []
                        || $call->var instanceof Node\Expr\ArrayDimFetch && $call->var->dim instanceof Node\Scalar\String_ && $call->var->dim->value === 'config';

                    if ($repository && ($literal === 'app.key' || $literal === 'chatom.modules' || (is_string($literal) && str_starts_with($literal, 'database.')))) {
                        $frameworkWrites[spl_object_id($call)] = true;
                        $frameworkWrites[spl_object_id($call->var)] = true;
                    }
                }
            }
            foreach ($finder->find($ast, static fn (Node $n): bool => true) as $n) {
                if (isset($frameworkWrites[spl_object_id($n)])) {
                    continue;
                }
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
    'packages/testkit/src/Contracts/PluginContractTestCase.php', // snapshots and reloads the test repository for config:cache

    'packages/core/src/Configuration/Internal/Services/DefinitionsLoader.php', // the single raw-config reader
    'packages/core/src/Configuration/Testing/ChatomConfig.php',                  // test-time writes
    'packages/core/src/Plugins/Plugins.php',                                     // reads chatom.modules before any definition exists (Plugins::module)
];

it('reads configuration only through compiled settings', function (): void {
    $actual = noRuntimeConfigViolations(dirname(__DIR__, 2), NO_RUNTIME_CONFIG_ALLOWED);
    expect($actual)->toBe([]);
});

it('detects every rule on the fixtures (negative control)', function (): void {
    $actual = noRuntimeConfigViolations(__DIR__.'/fixtures/config', []);
    expect(implode("\n", $actual)."\n")->toBe(file_get_contents(__DIR__.'/fixtures/config/expected.txt'));
});
