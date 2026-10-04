<?php

declare(strict_types=1);

/**
 * Scope-level collision check for the php channel of rename-terms.php (read-only).
 * For every class (methods, properties, constants, enum cases) and every function/method
 * body (parameters + variables) it reports a name that the rules would map onto another
 * name already present in the same scope, or two old names mapped onto one new name.
 *
 *   PHP_PARSER_AUTOLOAD=… php <this> [--ids=a,b]      (run from the repository root)
 * Exit 1 when a collision exists. Class-name collisions are checked by relayout/verify.
 */

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

$root = getcwd();
require getenv('PHP_PARSER_AUTOLOAD') ?: $root.'/vendor/autoload.php';
$plan = $root.'/plans/2026.09.26-№1-CHATOM-STABLE-API';
$rulesFile = getenv('P03_RULES') ?: $plan.'/artifacts/P03/rename-rules.csv';

// Reuse the renamer's form logic without executing its CLI switch.
$src = (string) file_get_contents(__DIR__.'/rename-terms.php');
$fnSrc = substr($src, (int) strpos($src, 'function words('), (int) strpos($src, 'function inScope(') - (int) strpos($src, 'function words('));
eval($fnSrc);

$ids = null;
foreach (array_slice($argv, 1) as $a) {
    if (str_starts_with($a, '--ids=')) {
        $ids = substr($a, 6);
    }
}
$rules = array_values(array_filter(loadRules($rulesFile, $ids), static fn (array $r): bool => in_array('php', $r['channels'], true) && $r['scope'] === ''));
$rename = static function (string $name) use ($rules): string {
    foreach ($rules as $r) {
        foreach (patterns($r) as $re => $to) {
            $name = (string) preg_replace($re, addcslashes($to, '\\$'), $name);
        }
    }

    return $name;
};

$check = static function (string $where, array $names) use ($rename): array {
    $out = [];
    $names = array_values(array_unique($names));
    $byNew = [];
    foreach ($names as $n) {
        $byNew[$rename($n)][] = $n;
    }
    foreach ($byNew as $new => $olds) {
        if (count($olds) > 1) {
            $out[] = "{$where}: ".implode(' + ', $olds)." -> {$new}";
        }
    }

    return $out;
};

$parser = (new ParserFactory)->createForHostVersion();
$finder = new NodeFinder;
exec('cd '.escapeshellarg($root)." && git ls-files '*.php' | grep -v -E '^(plans|audits|planning)/'", $files);
$hits = [];
foreach ($files as $file) {
    try {
        $ast = $parser->parse((string) file_get_contents($root.'/'.$file)) ?? [];
    } catch (Throwable) {
        continue;
    }
    foreach ($finder->findInstanceOf($ast, Node\Stmt\ClassLike::class) as $cl) {
        $members = [];
        foreach ($cl->getMethods() as $m) {
            $members[] = 'fn:'.$m->name->toString();
        }
        foreach ($cl->getProperties() as $p) {
            foreach ($p->props as $pp) {
                $members[] = '$'.$pp->name->toString();
            }
        }
        foreach ($finder->findInstanceOf($cl->stmts, Node\Param::class) as $param) {
            if ($param->flags !== 0 && $param->var instanceof Node\Expr\Variable && is_string($param->var->name)) {
                $members[] = '$'.$param->var->name; // promoted property
            }
        }
        foreach ($cl->getConstants() as $c) {
            foreach ($c->consts as $cc) {
                $members[] = 'const:'.$cc->name->toString();
            }
        }
        foreach ($finder->findInstanceOf($cl->stmts, Node\Stmt\EnumCase::class) as $case) {
            $members[] = 'case:'.$case->name->toString();
        }
        $hits = array_merge($hits, $check($file.' class '.($cl->name?->toString() ?? '?'), $members));
    }
    foreach ($finder->findInstanceOf($ast, Node\FunctionLike::class) as $fn) {
        $vars = [];
        foreach ($fn->getParams() as $p) {
            if ($p->var instanceof Node\Expr\Variable && is_string($p->var->name)) {
                $vars[] = $p->var->name;
            }
        }
        foreach ($finder->findInstanceOf($fn->getStmts() ?? [], Node\Expr\Variable::class) as $v) {
            if (is_string($v->name)) {
                $vars[] = $v->name;
            }
        }
        $line = $fn->getStartLine();
        $hits = array_merge($hits, $check("{$file}:{$line} vars", $vars));
    }
}
$hits = array_values(array_unique($hits));
sort($hits);
fwrite(STDOUT, implode("\n", $hits).($hits === [] ? '' : "\n"));
fwrite(STDERR, count($hits)." collisions\n");
exit($hits === [] ? 0 : 1);
