<?php

declare(strict_types=1);

/**
 * P04 design facts: projects the P03 design inventory onto final (post-P03) names and classifies it.
 * Read-only; run from the repository root (host PHP >= 8.3, nikic/php-parser ^5 via PHP_PARSER_AUTOLOAD):
 *
 *   PHP_PARSER_AUTOLOAD=<autoload.php> php <this> [--out=<dir>]
 *
 * Inputs (design artifacts, pre-execution): P03-design/facts/{types,xpkg-imports}.tsv, P03-design/module-map-p03.csv,
 * P03-design/rename-rules-p03.csv, P02-design/move-map-p02.csv. At execution time the same logic runs on
 * artifacts/P03/fqcn-final.tsv (see research/P04-design.md §3.0).
 *
 * Outputs (<out>, default artifacts/P04-design/facts):
 *   inventory-final.tsv  final_fqcn, package, module, zone, kind, flags, p02_fqcn, source
 *       zone: internal (\Internal\ segment) | public (module top-level) | exposed (P03 exposure, verdict P04.4)
 *             | root (package root provider/config/facade) | seam (Legacy\*, LegacyRegistration: removed by P05–PLAN3.P08)
 *             | testing (<Pkg>\Testing\*)
 *   xpkg-final.tsv       importer, owner, final_fqcn, zone, files (cross-package references after P03, grouped)
 *   members-final.tsv    final_fqcn, member, signature (public methods/properties/constants/cases of public|exposed|root|seam types
 *                        and of internal *Service classes (facade targets),
 *                        names in signatures translated to final FQCN; source = current tree)
 *   rename-final.tsv     pre-P02 fqcn -> final fqcn (every known type)
 */

$root = getcwd();
$plan = $root.'/plans/2026.09.26-№1-CHATOM-STABLE-API';
$p03 = $plan.'/artifacts/P03-design';
$out = $plan.'/artifacts/P04-design/facts';
foreach (array_slice($argv, 1) as $a) {
    if (str_starts_with($a, '--out=')) {
        $out = substr($a, 6);
    }
}
@mkdir($out, 0777, true);
require getenv('PHP_PARSER_AUTOLOAD') ?: $root.'/vendor/autoload.php';

// Reuse the P03 renamer (same rules, same patterns) — identical to fqcn-final.php.
$src = (string) file_get_contents($p03.'/scripts/rename-terms.php');
$start = (int) strpos($src, 'function words(');
eval(substr($src, $start, (int) strpos($src, 'function inScope(') - $start));
$rules = array_values(array_filter(
    loadRules(getenv('P03_RULES') ?: $p03.'/rename-rules-p03.csv', null),
    static fn (array $r): bool => in_array('php', $r['channels'], true) && $r['scope'] === '',
));
$rename = static function (string $s) use ($rules): string {
    foreach ($rules as $r) {
        foreach (patterns($r) as $re => $to) {
            $s = (string) preg_replace($re, $r['match'] === 'regex' ? $to : addcslashes($to, '\\$'), $s);
        }
    }

    return $s;
};

$csv = static function (string $file): array {
    $rows = array_map(static fn (string $l): array => str_getcsv($l, ',', '"', ''), file($file, FILE_IGNORE_NEW_LINES));
    $head = array_shift($rows);

    return array_map(static fn (array $r): array => array_combine($head, array_pad($r, count($head), '')), $rows);
};
$tsv = static function (string $file): array {
    $rows = array_map(static fn (string $l): array => explode("\t", $l), file($file, FILE_IGNORE_NEW_LINES));
    $head = array_shift($rows);

    return array_map(static fn (array $r): array => array_combine($head, array_pad($r, count($head), '')), $rows);
};

// post-P02 -> P03 new_fqcn (+note); pre-P02 -> post-P02
$moduleMap = [];
foreach ($csv($p03.'/module-map-p03.csv') as $r) {
    $moduleMap[$r['old_fqcn']] = $r;
}
$p02 = [];
foreach ($csv($plan.'/artifacts/P02-design/move-map-p02.csv') as $r) {
    if (in_array($r['action'], ['move', 'move+rename', 'path'], true)) {
        $p02[$r['old_fqcn']] = $r['new_fqcn'];
    }
}

$zone = static function (string $final, string $note): string {
    return match (true) {
        str_contains($final, '\\Internal\\') => 'internal',
        (bool) preg_match('/\\\\Legacy\\\\|\\\\LegacyRegistration$/', $final) => 'seam',
        (bool) preg_match('/^Chatom\\\\(\w+\\\\)?Testing\\\\/', $final) => 'testing',
        str_contains($note, 'exposed') => 'exposed',
        (bool) preg_match('/^Chatom\\\\(ChatManager|Chatom|ChatomServiceProvider)$|^Chatom\\\\\w+\\\\\w+(ServiceProvider|Config)$|^Chatom\\\\Facades\\\\/', $final) => 'root',
        default => 'public',
    };
};
$moduleOf = static function (string $final, string $pkg): string {
    $parts = explode('\\', $final);
    if ($pkg === 'core') {
        return count($parts) > 2 ? $parts[1] : '(root)';
    }
    // companions: Chatom\<Pkg>\<SubModule|Layer>\… ; forum sub-modules are the 3rd segment
    return $pkg === 'forum' && count($parts) > 3 && ! in_array($parts[2], ['Internal', 'Contracts', 'Data', 'Enums', 'Events', 'Exceptions', 'Models', 'Http', 'Testing', 'Legacy'], true)
        ? 'Forum\\'.$parts[2] : $parts[1];
};

$inventory = [];
$finalOf = [];   // post-P02 fqcn -> final
foreach ($tsv($p03.'/facts/types.tsv') as $t) {
    $row = $moduleMap[$t['fqcn']] ?? null;
    if ($row === null) {
        fwrite(STDERR, "NO MAP ROW {$t['fqcn']}\n");
        exit(1);
    }
    if ($row['action'] === 'merge') {
        $finalOf[$t['fqcn']] = $rename($row['new_fqcn']);   // bridge removed; refs go to the pilot class

        continue;
    }
    $final = $rename($row['new_fqcn']);
    $pkg = $rename($row['new_package']);
    $finalOf[$t['fqcn']] = $final;
    $inventory[$final] = [
        'final_fqcn' => $final, 'package' => $pkg, 'module' => $moduleOf($final, $pkg),
        'zone' => $zone($final, $row['note']), 'kind' => $t['kind'], 'flags' => $t['flags'],
        'p02_fqcn' => $t['fqcn'], 'source' => $t['path'],
    ];
}
ksort($inventory);
$preToFinal = [];
foreach ($inventory as $i) {
    $pre = array_search($i['p02_fqcn'], $p02, true);
    $preToFinal[$pre === false ? $i['p02_fqcn'] : $pre] = $i['final_fqcn'];
}
foreach ($finalOf as $post => $final) {
    $pre = array_search($post, $p02, true);
    $preToFinal[$pre === false ? $post : $pre] ??= $final;
}
ksort($preToFinal);

$write = static function (string $file, array $head, array $rows): void {
    $lines = [implode("\t", $head)];
    foreach ($rows as $r) {
        $lines[] = implode("\t", array_map(static fn ($k) => (string) $r[$k], $head));
    }
    file_put_contents($file, implode("\n", $lines)."\n");
};
$write($out.'/inventory-final.tsv', ['final_fqcn', 'package', 'module', 'zone', 'kind', 'flags', 'p02_fqcn', 'source'], $inventory);
$write($out.'/rename-final.tsv', ['pre_fqcn', 'final_fqcn'], array_map(
    static fn ($k, $v) => ['pre_fqcn' => $k, 'final_fqcn' => $v], array_keys($preToFinal), $preToFinal,
));

// cross-package references after P03 (core->companion rows are P02.3/P02.4 seams; kept for visibility, flagged)
$x = [];
foreach ($tsv($p03.'/facts/xpkg-imports.tsv') as $r) {
    $final = $finalOf[$r['fqcn']] ?? $rename($r['fqcn']);
    $importer = $r['importer'] === 'voice' ? 'voice-message' : $rename($r['importer']);
    $owner = $rename($r['owner']);
    $k = "{$importer}\t{$owner}\t{$final}";
    $x[$k] ??= ['importer' => $importer, 'owner' => $owner, 'final_fqcn' => $final,
        'zone' => $inventory[$final]['zone'] ?? 'unknown', 'files' => 0];
    $x[$k]['files']++;
}
ksort($x);
$write($out.'/xpkg-final.tsv', ['importer', 'owner', 'final_fqcn', 'zone', 'files'], $x);

// public members of non-internal types, from the current tree, names translated to final FQCN
$parser = (new PhpParser\ParserFactory())->createForHostVersion();
$printer = new PhpParser\PrettyPrinter\Standard();
$members = [];
$translate = static function (string $sig) use ($preToFinal, $rename): string {
    // FQCNs first (pre-P02 spelling -> final), then P03 term rules on the remaining text (parameter names etc.)
    return $rename((string) preg_replace_callback('/\\\\?Chatom(?:\\\\\w+)+/', static function (array $m) use ($preToFinal): string {
        $n = ltrim($m[0], '\\');

        return $preToFinal[$n] ?? $n;
    }, $sig));
};
$typeStr = static function (?PhpParser\Node $t) use (&$typeStr): string {
    return match (true) {
        $t === null => '',
        $t instanceof PhpParser\Node\NullableType => '?'.$typeStr($t->type),
        $t instanceof PhpParser\Node\UnionType => implode('|', array_map($typeStr, $t->types)),
        $t instanceof PhpParser\Node\IntersectionType => implode('&', array_map($typeStr, $t->types)),
        $t instanceof PhpParser\Node\Name => $t->hasAttribute('resolvedName') ? $t->getAttribute('resolvedName')->toString() : $t->toString(),
        $t instanceof PhpParser\Node\Identifier => $t->toString(),
        default => '?',
    };
};
foreach ($inventory as $i) {
    // services behind the facade are internal after P03 but are the input of the Application API design (P04.2)
    $facadeTarget = (bool) preg_match('/\\\\Internal\\\\Services\\\\\w+Service$/', $i['final_fqcn']);
    if ((! in_array($i['zone'], ['public', 'exposed', 'root', 'seam'], true) && ! $facadeTarget) || ! str_starts_with($i['source'], 'packages/')) {
        continue;
    }
    $ast = $parser->parse((string) file_get_contents($root.'/'.$i['source']));
    $tr = new PhpParser\NodeTraverser(new PhpParser\NodeVisitor\NameResolver());
    $ast = $tr->traverse($ast);
    $finder = new PhpParser\NodeFinder();
    $cls = $finder->findFirstInstanceOf($ast, PhpParser\Node\Stmt\ClassLike::class);
    if ($cls === null) {
        continue;
    }
    $isIface = $cls instanceof PhpParser\Node\Stmt\Interface_;
    foreach ($cls->stmts as $s) {
        if ($s instanceof PhpParser\Node\Stmt\ClassMethod && ($isIface || $s->isPublic())) {
            $params = array_map(static fn (PhpParser\Node\Param $p): string => trim(
                ($p->flags !== 0 ? 'promoted ' : '').$typeStr($p->type).' '.($p->variadic ? '...' : '').'$'.$p->var->name
                .($p->default !== null ? ' = '.$printer->prettyPrintExpr($p->default) : '')
            ), $s->params);
            $sig = ($s->isStatic() ? 'static ' : '').$s->name->toString().'('.implode(', ', $params).')'
                .($s->returnType !== null ? ': '.$typeStr($s->returnType) : '');
            $members[] = ['final_fqcn' => $i['final_fqcn'], 'member' => 'method', 'signature' => $translate($sig)];
        } elseif ($s instanceof PhpParser\Node\Stmt\Property && $s->isPublic()) {
            foreach ($s->props as $p) {
                $members[] = ['final_fqcn' => $i['final_fqcn'], 'member' => 'property', 'signature' => $translate($typeStr($s->type).' $'.$p->name)];
            }
        } elseif ($s instanceof PhpParser\Node\Stmt\ClassConst && ($isIface || $s->isPublic())) {
            foreach ($s->consts as $c) {
                $members[] = ['final_fqcn' => $i['final_fqcn'], 'member' => 'const', 'signature' => $c->name->toString()];
            }
        } elseif ($s instanceof PhpParser\Node\Stmt\EnumCase) {
            $members[] = ['final_fqcn' => $i['final_fqcn'], 'member' => 'case', 'signature' => $rename($s->name->toString()
                .($s->expr !== null ? ' = '.$printer->prettyPrintExpr($s->expr) : ''))];
        }
    }
}
$write($out.'/members-final.tsv', ['final_fqcn', 'member', 'signature'], $members);

$z = array_count_values(array_column($inventory, 'zone'));
ksort($z);
fwrite(STDOUT, sprintf("types=%d zones=%s xpkg=%d members=%d\n", count($inventory), json_encode($z), count($x), count($members)));
