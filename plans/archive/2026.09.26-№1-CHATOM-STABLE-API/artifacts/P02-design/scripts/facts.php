<?php

declare(strict_types=1);

/**
 * P02 design fact dump (read-only). Reproduce from the repository root:
 *
 *   composer require --working-dir=$SCRATCH/pp nikic/php-parser:^5.4
 *   PHP_PARSER_AUTOLOAD=$SCRATCH/pp/vendor/autoload.php \
 *     php plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P02-design/scripts/facts.php
 *
 * Writes artifacts/P02-design/facts/*.tsv next to this script (or P02_FACTS_OUT). Deterministic (sorted output).
 */

use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;

require getenv('PHP_PARSER_AUTOLOAD') ?: die("PHP_PARSER_AUTOLOAD is not set\n");

$root = getcwd();
$here = dirname(__DIR__);
$out = getenv('P02_FACTS_OUT') ?: $here.'/facts';
@mkdir($out, 0777, true);

$git = static fn (string $args): array => array_values(array_filter(explode("\n", (string) shell_exec("git -C ".escapeshellarg($root)." $args"))));
$parser = (new ParserFactory)->createForHostVersion();

/** @return array{ns:string, decls:list<string>, refs:list<array{fq:string, orig:string, line:int}>, strings:list<array{v:string,line:int}>} */
$analyse = static function (string $code) use ($parser): array {
    $ast = $parser->parse($code) ?? [];
    $collector = new class extends NodeVisitorAbstract {
        public string $ns = '';
        public array $decls = [];
        public array $refs = [];
        public array $strings = [];

        public function enterNode(Node $node)
        {
            if ($node instanceof Node\Stmt\Namespace_) {
                $this->ns = $node->name?->toString() ?? '';
            }
            if ($node instanceof Node\Stmt\ClassLike && $node->name !== null) {
                $this->decls[] = ltrim($this->ns.'\\'.$node->name->toString(), '\\');
            }
            if ($node instanceof Node\Name && ! $node instanceof Node\Name\Relative) {
                $orig = $node->getAttribute('originalName');
                $parent = $node->getAttribute('parent');
                $this->refs[] = [
                    'fq' => $node->toString(),
                    'orig' => $orig instanceof Node\Name ? $orig->toCodeString() : $node->toCodeString(),
                    'line' => $node->getStartLine(),
                ];
            }
            if ($node instanceof Node\Scalar\String_ && str_contains($node->value, 'Chatom\\')) {
                $this->strings[] = ['v' => $node->value, 'line' => $node->getStartLine()];
            }

            return null;
        }
    };
    $t = new NodeTraverser;
    $t->addVisitor(new NameResolver(null, ['preserveOriginalNames' => true, 'replaceNodes' => true]));
    $t->addVisitor($collector);
    $t->traverse($ast);

    return ['ns' => $collector->ns, 'decls' => $collector->decls, 'refs' => $collector->refs, 'strings' => $collector->strings];
};

$write = static function (string $file, array $header, array $rows) use ($out): void {
    sort($rows);
    $fh = fopen($out.'/'.$file, 'w');
    fwrite($fh, implode("\t", $header)."\n");
    foreach ($rows as $r) {
        fwrite($fh, implode("\t", $r)."\n");
    }
    fclose($fh);
};

// 1. Inventory of declared types per package.
$inventory = [];
$fileInfo = [];
foreach ($git("ls-files 'packages/*/src/*.php'") as $path) {
    $pkg = explode('/', $path)[1];
    $info = $analyse((string) file_get_contents($root.'/'.$path));
    $fileInfo[$path] = $info;
    foreach ($info['decls'] as $fq) {
        $inventory[$fq] = ['pkg' => $pkg, 'path' => $path];
    }
}
$write('inventory.tsv', ['package', 'fqcn', 'path'], array_map(
    static fn (string $fq, array $v): array => [$v['pkg'], $fq, $v['path']],
    array_keys($inventory),
    $inventory,
));

// 2. Move map validation.
$map = array_map('str_getcsv', array_slice(file($here.'/move-map-p02.csv', FILE_IGNORE_NEW_LINES), 1));
$check = [];
$moved = [];      // old fq => [new fq, new pkg, action, item]
foreach ($map as [$item, $action, $old, $new, $pkg]) {
    if ($action === 'new') {
        $check[] = [$item, $action, $new, isset($inventory[$new]) ? 'ERROR:exists' : 'ok'];
        continue;
    }
    $check[] = [$item, $action, $old, isset($inventory[$old]) ? 'ok:'.$inventory[$old]['path'] : 'ERROR:missing'];
    $moved[$old] = [$new, $pkg, $action, $item];
}
$write('move-check.tsv', ['item', 'action', 'fqcn', 'status'], $check);

// Package of a type after P02 (companions own their roots; everything else by current file).
$pkgAfter = static function (string $fq) use ($moved, $inventory): ?string {
    if (isset($moved[$fq])) {
        return $moved[$fq][2] === 'delete' ? 'deleted' : explode('|', $moved[$fq][1])[0];
    }
    if (isset($inventory[$fq])) {
        $pkg = $inventory[$fq]['pkg'];

        return $pkg === 'delivery' ? 'webhooks' : $pkg;
    }

    return null;
};

// 3. Implicit same-namespace references from moved files to types that stay.
$siblings = [];
foreach ($moved as $old => [$new, $pkg, $action]) {
    if (! isset($inventory[$old]) || in_array($action, ['delete'], true)) {
        continue;
    }
    $path = $inventory[$old]['path'];
    $info = $fileInfo[$path];
    $oldNs = substr($old, 0, (int) strrpos($old, '\\'));
    foreach ($info['refs'] as $ref) {
        if (str_contains($ref['orig'], '\\')) {
            continue; // qualified or imported alias path
        }
        $fq = $ref['fq'];
        if (! isset($inventory[$fq]) || in_array($fq, $info['decls'], true)) {
            continue;
        }
        $refNs = substr($fq, 0, (int) strrpos($fq, '\\'));
        $imported = $refNs !== $oldNs;
        if ($imported || isset($moved[$fq])) {
            continue; // imported explicitly, or Rector rewrites it (moved too)
        }
        $siblings[$path."\t".$fq] = [$path, $old, $fq, (string) $ref['line']];
    }
}
$write('implicit-siblings.tsv', ['path', 'moved_fqcn', 'stays_fqcn_unqualified', 'first_line'], array_values($siblings));

// 4. References to every mapped old FQCN (PHP names, PHP strings, non-PHP files).
$refs = [];
$phpFiles = $git("ls-files '*.php' ':!plans' ':!audits' ':!planning'");
foreach ($phpFiles as $path) {
    $info = $fileInfo[$path] ?? $analyse((string) file_get_contents($root.'/'.$path));
    $seen = [];
    foreach ($info['refs'] as $ref) {
        if (isset($moved[$ref['fq']]) && ! isset($seen['n'.$ref['fq']])) {
            $seen['n'.$ref['fq']] = true;
            $refs[] = [$ref['fq'], 'php-name', $path, (string) $ref['line']];
        }
    }
    foreach ($info['strings'] as $s) {
        foreach ($moved as $old => $_) {
            if (str_contains($s['v'], $old)) {
                $refs[] = [$old, 'php-string', $path, (string) $s['line']];
            }
        }
    }
}
$nonPhp = $git("ls-files ':!*.php' ':!plans' ':!audits' ':!planning' ':!clients' ':!*.png' ':!*.svg'");
foreach ($nonPhp as $path) {
    $lines = @file($root.'/'.$path) ?: [];
    foreach ($lines as $n => $line) {
        if (! str_contains($line, 'Chatom\\')) {
            continue;
        }
        $norm = str_replace('\\\\', '\\', $line);
        foreach ($moved as $old => $_) {
            if (preg_match('/'.preg_quote($old, '/').'(?![A-Za-z0-9_])/', $norm)) {
                $refs[] = [$old, 'non-php', $path, (string) ($n + 1)];
            }
        }
    }
}
$write('refs.tsv', ['old_fqcn', 'kind', 'path', 'line'], $refs);

// 5. Test ownership (root tests -> package), P02.6 input.
$keepRoot = '#^tests/(Arch|Consumer|Consumers|Performance|Regression|Golden|Fixtures|Support)/|^tests/(TestCase|Pest)\.php$#';
$heur = [
    'webhooks' => '/webhook_(deliveries|endpoints)|chatom:(relay|redrive)|chatom\.webhooks\.|->webhooks\(/i',
    'attachments' => '/chatom\.channels\.attachments|\/attachments[\'"\/]|chatom_attachments|UploadedFile::fake|[\'"]attachments[\'"]\s*=>\s*\[\s*\[/i',
    'presence' => '/chatom\.(presence|typing)\.|\/(presence|typing)[\'"\/]/i',
    'search' => '/chatom\.channels\.search|\/search[\'"?]/i',
    'broadcasting' => '/drivers\.broadcast[\'"]\s*(=>|,)\s*[\'"](redis|echo)/i',
];
$deps = ['voice' => ['attachments']];
$owners = [];
foreach ($git("ls-files 'tests/*.php'") as $path) {
    if (preg_match($keepRoot, $path)) {
        $owners[] = [$path, 'root', 'kept-dir', '-', '-'];
        continue;
    }
    $code = (string) file_get_contents($root.'/'.$path);
    $info = $analyse($code);
    $byClass = [];
    foreach ($info['refs'] as $ref) {
        $p = $pkgAfter($ref['fq']);
        if ($p !== null && $p !== 'core' && $p !== 'deleted' && $p !== 'full') {
            $byClass[$p] = true;
        }
    }
    foreach ($info['strings'] as $s) {
        $p = $pkgAfter(ltrim($s['v'], '\\'));
        if ($p !== null && $p !== 'core' && $p !== 'deleted') {
            $byClass[$p] = true;
        }
    }
    $byHeur = [];
    foreach ($heur as $p => $re) {
        if (preg_match($re, $code)) {
            $byHeur[$p] = true;
        }
    }
    $set = $byClass + $byHeur;
    foreach ($deps as $p => $req) {
        if (isset($set[$p])) {
            foreach ($req as $r) {
                unset($set[$r]);
            }
        }
    }
    ksort($set);
    $owner = match (count($set)) {
        0 => 'core',
        1 => array_key_first($set),
        default => 'root-integration',
    };
    $owners[] = [$path, $owner, 'classes='.(implode(',', array_keys($byClass)) ?: '-'), 'heuristic='.(implode(',', array_keys($byHeur)) ?: '-'), preg_replace('#^tests/#', '', $path)];
}
$write('test-owner.tsv', ['path', 'owner', 'by_class', 'by_heuristic', 'rel'], $owners);

// 6. Composer and npm names.
$names = [];
foreach ($git("grep -nE 'axioma-studio/chatom|\"chatom/(poll|forum|voice)\"|chatom/(poll|forum|voice)[: \"]' -- ':!plans' ':!audits' ':!planning'") as $hit) {
    [$p, $l] = explode(':', $hit, 3);
    $names[] = [$p, $l];
}
$write('composer-name-refs.tsv', ['path', 'line'], $names);
$npm = [];
foreach ($git("grep -nE '@chatom/' -- ':!plans' ':!audits' ':!planning' ':!clients'") as $hit) {
    [$p, $l] = explode(':', $hit, 3);
    $npm[] = [$p, $l];
}
$write('npm-name-refs-outside-clients.tsv', ['path', 'line'], $npm);

fwrite(STDOUT, sprintf(
    "inventory=%d moved=%d siblings=%d refs=%d tests=%d composer-refs=%d npm-refs=%d\n",
    count($inventory), count($moved), count($siblings), count($refs), count($owners), count($names), count($npm),
));
