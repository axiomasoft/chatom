<?php

declare(strict_types=1);

/**
 * P03 design facts (read-only). Run from the repository root:
 *
 *   PHP_PARSER_AUTOLOAD=<dir>/vendor/autoload.php php <plan>/artifacts/P03-design/scripts/facts.php
 *
 * Reads packages/*\/src at the current checkout plus the normative P02 map
 * (artifacts/P02-design/move-map-p02.csv) and writes, under artifacts/P03-design/facts/:
 *   types.tsv          every type after P02: package, fqcn, kind, flags, extends, current path
 *   xpkg-imports.tsv   post-P02 cross-package references: importer package, file, fqcn, owner
 *   config-refs.tsv    FQCNs named by package config/stubs and imported by examples/** (consumer apps)
 * Types that P02 creates (action=new) come from the map; their kind is given in NEW_KINDS.
 * Design snapshot facts use the pre-P02 checkout on purpose (P03 runs after P02; the map
 * translates names). On a post-P02 checkout the translation is the identity; the executor
 * regenerates with P03_FACTS_OUT=var/p03/facts (research/P03-design.md §4 P03.1 step 1).
 */

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

$root = getcwd();
require getenv('PHP_PARSER_AUTOLOAD') ?: $root.'/vendor/autoload.php';
$plan = $root.'/plans/2026.09.26-№1-CHATOM-STABLE-API';
$out = getenv('P03_FACTS_OUT') ?: $plan.'/artifacts/P03-design/facts'; // executor: var/p03/facts
@mkdir($out, 0777, true);

/** Kinds of P02-created types (move-map-p02.csv action=new) — from research/P02-design.md §4. */
const NEW_KINDS = [
    'Chatom\Outbox\Contracts\OutboxConsumer' => 'interface',
    'Chatom\Plugins\Legacy\MessagePurgeParticipant' => 'interface',
    'Chatom\Plugins\Legacy\Pruner' => 'interface',
    'Chatom\Plugins\Legacy\DoctorSliceContributor' => 'interface',
    'Chatom\Plugins\Legacy\PanelSchemaContributor' => 'interface',
    'Chatom\Plugins\Legacy\MessageContribution' => 'interface',
    'Chatom\Plugins\Legacy\CapabilityEvaluator' => 'interface',
    'Chatom\Plugins\Legacy\ProvidesErrorCode' => 'interface',
];

// ---- P02 translation -------------------------------------------------------------
$p02 = [];
$created = [];
foreach (array_slice(file($plan.'/artifacts/P02-design/move-map-p02.csv', FILE_IGNORE_NEW_LINES), 1) as $line) {
    [, $action, $old, $new, $pkg] = str_getcsv($line);
    if ($action === 'new') {
        $created[$new] = $pkg;
    } elseif ($action === 'delete') {
        $p02[$old] = null;
    } elseif ($action === 'split') {
        $p02[$old] = null; // targets are listed as action=new rows
    } else {
        $p02[$old] = [$new, $pkg];
    }
}
$translate = static function (string $fqcn, string $pkg) use ($p02): ?array {
    if (array_key_exists($fqcn, $p02)) {
        return $p02[$fqcn];
    }
    if ($pkg === 'push' || $pkg === 'delivery') {
        return null; // push deleted by P02.1; delivery fully mapped by P02.3
    }

    return [$fqcn, $pkg];
};

// ---- parse --------------------------------------------------------------------
$parser = (new ParserFactory)->createForHostVersion();
$finder = new NodeFinder;
exec('cd '.escapeshellarg($root)." && git ls-files 'packages/*/src/*.php'", $files);
sort($files);
$types = [];      // post fqcn => row
$refs = [];       // [pkgAfter, file, referencedOldFqcn]
foreach ($files as $file) {
    $pkg = explode('/', $file)[1];
    $ast = $parser->parse((string) file_get_contents($root.'/'.$file)) ?? [];
    $t = new NodeTraverser;
    $t->addVisitor(new NameResolver);
    $ast = $t->traverse($ast);
    $fileTypes = [];
    foreach ($finder->findInstanceOf($ast, Node\Stmt\ClassLike::class) as $cl) {
        if ($cl->namespacedName === null) {
            continue;
        }
        $old = $cl->namespacedName->toString();
        $tr = $translate($old, $pkg);
        if ($tr === null) {
            continue;
        }
        $kind = match (true) {
            $cl instanceof Node\Stmt\Interface_ => 'interface',
            $cl instanceof Node\Stmt\Trait_ => 'trait',
            $cl instanceof Node\Stmt\Enum_ => 'enum',
            default => 'class',
        };
        $flags = [];
        if ($cl instanceof Node\Stmt\Class_) {
            foreach (['final' => $cl->isFinal(), 'abstract' => $cl->isAbstract(), 'readonly' => $cl->isReadonly()] as $f => $on) {
                if ($on) {
                    $flags[] = $f;
                }
            }
        }
        $extends = $cl instanceof Node\Stmt\Class_ && $cl->extends ? $cl->extends->toString() : '';
        $types[$tr[0]] = ['pkg' => $tr[1], 'fqcn' => $tr[0], 'old' => $old, 'kind' => $kind, 'flags' => implode(',', $flags) ?: '-', 'extends' => $extends ?: '-', 'path' => $file];
        $fileTypes[] = $tr[1];
    }
    $after = $fileTypes[0] ?? null;
    if ($after === null) {
        continue;
    }
    $seen = [];
    foreach ($finder->findInstanceOf($ast, Node\Name::class) as $name) {
        $n = $name->toString();
        if (str_starts_with($n, 'Chatom\\') && ! isset($seen[$n])) {
            $seen[$n] = true;
            $refs[] = [$after, $file, $n];
        }
    }
}
foreach ($created as $fqcn => $pkg) {
    if (isset($types[$fqcn])) {
        continue; // post-P02 checkout: the type exists and was parsed with full metadata
    }
    $types[$fqcn] = ['pkg' => $pkg, 'fqcn' => $fqcn, 'old' => '(new in P02)', 'kind' => NEW_KINDS[$fqcn] ?? 'class', 'flags' => '-', 'extends' => '-', 'path' => '(new in P02)'];
}

// exception detection through the in-repo parent chain
$parentOf = [];
foreach ($types as $row) {
    $parentOf[$row['old']] = $row['extends'];
}
$isException = static function (string $old) use ($parentOf): bool {
    for ($i = 0, $c = $old; $i < 10 && $c !== '-' && $c !== ''; $i++) {
        if (preg_match('/(Exception|Error)$/', $c) && ! str_starts_with($c, 'Chatom\\')) {
            return true;
        }
        $c = $parentOf[$c] ?? '-';
    }

    return false;
};
ksort($types);
$fh = fopen($out.'/types.tsv', 'w');
fwrite($fh, "package\tfqcn\tkind\tflags\textends\texception\tpath\n");
foreach ($types as $row) {
    fwrite($fh, implode("\t", [$row['pkg'], $row['fqcn'], $row['kind'], $row['flags'], $row['extends'], $isException($row['old']) ? 'yes' : 'no', $row['path']])."\n");
}
fclose($fh);

// ---- cross-package references (post-P02 names) ----------------------------------
$owner = [];
foreach ($types as $row) {
    $owner[$row['fqcn']] = $row['pkg'];
}
$rows = [];
foreach ($refs as [$pkg, $file, $old]) {
    $tr = $p02[$old] ?? [$old, null];
    if ($tr === null) {
        continue;
    }
    $fq = $tr[0];
    $own = $owner[$fq] ?? null;
    if ($own !== null && $own !== $pkg) {
        $rows[] = implode("\t", [$pkg, $file, $fq, $own]);
    }
}
$rows = array_values(array_unique($rows));
sort($rows);
file_put_contents($out.'/xpkg-imports.tsv', "importer\tfile\tfqcn\towner\n".implode("\n", $rows)."\n");

// ---- FQCNs named by consumer-editable package config and stubs (post-P02 names) ------
exec('cd '.escapeshellarg($root)." && git ls-files 'packages/*/config/*.php' 'packages/*/stubs/*'", $cfgFiles);
$cfg = [];
foreach ($cfgFiles as $file) {
    preg_match_all('/Chatom(?:\\\\{1,2}[A-Za-z0-9_]+)+/', (string) file_get_contents($root.'/'.$file), $m);
    foreach ($m[0] as $hit) {
        $fq = str_replace('\\\\', '\\', $hit);
        $fq = ($p02[$fq] ?? [$fq])[0] ?? null;
        if ($fq !== null && isset($owner[$fq])) {
            $cfg[] = $file."\t".$fq;
        }
    }
}
// Consumer reference apps (examples/**) import only public seams (ExampleSurfaceTest).
exec('cd '.escapeshellarg($root)." && git ls-files 'examples/*.php'", $exFiles);
foreach ($exFiles as $file) {
    preg_match_all('/^use\s+(Chatom\\\\[A-Za-z0-9_\\\\]+)/m', (string) file_get_contents($root.'/'.$file), $m);
    foreach ($m[1] as $fq) {
        $fq = ($p02[$fq] ?? [$fq])[0] ?? null;
        if ($fq !== null) {
            $cfg[] = $file."\t".$fq;
        }
    }
}
$cfg = array_values(array_unique($cfg));
sort($cfg);
file_put_contents($out.'/config-refs.tsv', "file\tfqcn\n".implode("\n", $cfg)."\n");
fwrite(STDOUT, sprintf("types=%d xpkg=%d config-refs=%d\n", count($types), count($rows), count($cfg)));
