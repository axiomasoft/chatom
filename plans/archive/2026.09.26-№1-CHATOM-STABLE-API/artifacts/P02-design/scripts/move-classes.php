<?php

declare(strict_types=1);

/**
 * P02 class mover driven by artifacts/P02-design/move-map-p02.csv (normative map).
 * Rector's RenameClassRector rewrites references only (research/P02-design-rag.md E2),
 * so declarations, file locations, implicit same-namespace siblings and string FQCNs
 * are handled here. Run from the repository root, one item at a time, in this order:
 *
 *   php <this> imports   --item=P02.2   # add explicit `use` for staying same-namespace siblings
 *   php <this> rector    --item=P02.2   # writes var/p02/rector-P02.2.php; then run:
 *   vendor/bin/rector process --config=var/p02/rector-P02.2.php
 *   php <this> relocate  --item=P02.2   # git mv + namespace/class declaration rewrite
 *   php <this> strings   --item=P02.2   # string / docs FQCN replacement (both escape forms)
 *   php <this> verify    --item=P02.2   # exit 1 if any old FQCN of the item is still referenced
 *
 * Needs nikic/php-parser ^5 (vendor/, transitive via phpunit/php-code-coverage) or
 * PHP_PARSER_AUTOLOAD=<autoload.php>. Rows with action new|delete|split are ignored.
 */

use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;

$root = getcwd();
require getenv('PHP_PARSER_AUTOLOAD') ?: $root.'/vendor/autoload.php';

[$command, $item] = [$argv[1] ?? '', null];
foreach (array_slice($argv, 2) as $arg) {
    if (str_starts_with($arg, '--item=')) {
        $item = substr($arg, 7);
    }
}
$mapFile = getenv('P02_MOVE_MAP') ?: $root.'/plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P02-design/move-map-p02.csv';
if ($item === null || ! in_array($command, ['imports', 'rector', 'relocate', 'strings', 'verify'], true)) {
    fwrite(STDERR, "usage: move-classes.php imports|rector|relocate|strings|verify --item=P02.N\n");
    exit(2);
}

/** @var list<array{item:string, action:string, old:string, new:string, pkg:string}> $rows */
$rows = [];
foreach (array_slice(file($mapFile, FILE_IGNORE_NEW_LINES), 1) as $line) {
    [$i, $action, $old, $new, $pkg] = str_getcsv($line);
    if ($i === $item && in_array($action, ['move', 'path', 'move+rename'], true)) {
        $rows[] = compact('action', 'old', 'new', 'pkg') + ['item' => $i];
    }
}
if ($rows === []) {
    fwrite(STDERR, "no movable rows for {$item}\n");
    exit(2);
}

$sh = static function (string $cmd) use ($root): string {
    exec('cd '.escapeshellarg($root).' && '.$cmd.' 2>&1', $out, $code);
    if ($code !== 0) {
        fwrite(STDERR, "FAILED: {$cmd}\n".implode("\n", $out)."\n");
        exit(1);
    }

    return implode("\n", $out);
};

/** Current path of a declared type (scan of packages/*\/src). */
$locate = static function (string $fqcn) use ($root): ?string {
    static $index = null;
    if ($index === null) {
        $index = [];
        exec('cd '.escapeshellarg($root)." && git ls-files 'packages/*/src/*.php'", $files);
        foreach ($files as $file) {
            $code = (string) file_get_contents($root.'/'.$file);
            $ns = preg_match('/^namespace\s+([^;]+);/m', $code, $m) ? $m[1] : '';
            if (preg_match_all('/^(?:final\s+|abstract\s+|readonly\s+)*(?:class|interface|trait|enum)\s+(\w+)/m', $code, $c)) {
                foreach ($c[1] as $short) {
                    $index[ltrim($ns.'\\'.$short, '\\')] = $file;
                }
            }
        }
    }

    return $index[$fqcn] ?? null;
};

$targetPath = static function (string $fqcn, string $pkg): string {
    $studly = str_replace(' ', '', ucwords(str_replace('-', ' ', $pkg)));
    $prefix = $pkg === 'core' ? 'Chatom\\' : 'Chatom\\'.$studly.'\\';
    if (! str_starts_with($fqcn, $prefix)) {
        fwrite(STDERR, "target {$fqcn} is outside package root {$prefix}\n");
        exit(1);
    }

    return 'packages/'.$pkg.'/src/'.str_replace('\\', '/', substr($fqcn, strlen($prefix))).'.php';
};

switch ($command) {
    case 'imports':
        $parser = (new ParserFactory)->createForHostVersion();
        $movedOld = array_column($rows, 'old');
        foreach ($rows as $row) {
            $path = $locate($row['old']);
            if ($path === null) {
                fwrite(STDERR, "missing {$row['old']}\n");
                exit(1);
            }
            $code = (string) file_get_contents($root.'/'.$path);
            $oldNs = substr($row['old'], 0, (int) strrpos($row['old'], '\\'));
            $newNs = substr($row['new'], 0, (int) strrpos($row['new'], '\\'));
            if ($oldNs === $newNs) {
                continue;
            }
            $collector = new class extends NodeVisitorAbstract {
                /** @var array<string, true> */
                public array $unqualified = [];

                public function enterNode(Node $node)
                {
                    if ($node instanceof Node\Name && ! $node instanceof Node\Name\FullyQualified) {
                        return null;
                    }
                    if ($node instanceof Node\Name\FullyQualified) {
                        $orig = $node->getAttribute('originalName');
                        if ($orig instanceof Node\Name && ! $orig->isQualified() && ! $orig->isFullyQualified()) {
                            $this->unqualified[$node->toString()] = true;
                        }
                    }

                    return null;
                }
            };
            $t = new NodeTraverser;
            $t->addVisitor(new NameResolver(null, ['preserveOriginalNames' => true, 'replaceNodes' => true]));
            $t->addVisitor($collector);
            $t->traverse($parser->parse($code) ?? []);
            $add = [];
            foreach (array_keys($collector->unqualified) as $fq) {
                $ns = substr($fq, 0, (int) strrpos($fq, '\\'));
                if ($ns === $oldNs && $fq !== $row['old'] && ! in_array($fq, $movedOld, true) && $locate($fq) !== null
                    && ! preg_match('/^use\s+'.preg_quote($fq, '/').';/m', $code)) {
                    $add[] = 'use '.$fq.';';
                }
            }
            if ($add === []) {
                continue;
            }
            sort($add);
            $code = preg_replace('/^(namespace\s+[^;]+;\n\n)/m', '$1'.implode("\n", $add)."\n", $code, 1);
            file_put_contents($root.'/'.$path, $code);
            fwrite(STDOUT, "imports {$path}: ".implode(' ', $add)."\n");
        }
        break;

    case 'rector':
        @mkdir($root.'/var/p02', 0777, true);
        $renames = [];
        foreach ($rows as $row) {
            if ($row['old'] !== $row['new']) {
                $renames[$row['old']] = $row['new'];
            }
        }
        ksort($renames);
        file_put_contents($root."/var/p02/rename-{$item}.php", "<?php\n\nreturn ".var_export($renames, true).";\n");
        file_put_contents($root."/var/p02/rector-{$item}.php", <<<PHP
            <?php

            declare(strict_types=1);

            use Rector\\Config\\RectorConfig;
            use Rector\\Renaming\\Rector\\Name\\RenameClassRector;

            return RectorConfig::configure()
                ->withPaths([__DIR__.'/../../packages', __DIR__.'/../../tests', __DIR__.'/../../scripts'])
                ->withSkip([__DIR__.'/../../packages/*/vendor', __DIR__.'/../../tests/Arch/fixtures', __DIR__.'/../../tests/Arch/__snapshots__'])
                ->withConfiguredRule(RenameClassRector::class, require __DIR__.'/rename-{$item}.php');

            PHP);
        fwrite(STDOUT, sprintf("wrote var/p02/rector-%s.php (%d renames)\n", $item, count($renames)));
        break;

    case 'relocate':
        foreach ($rows as $row) {
            $from = $locate($row['old']) ?? $locate($row['new']);
            $to = $targetPath($row['new'], $row['pkg']);
            if ($from === null) {
                fwrite(STDERR, "cannot locate {$row['old']}\n");
                exit(1);
            }
            // __DIR__-relative paths (routes, migrations, config) must keep pointing at
            // the same target after the file changes depth.
            $code = (string) file_get_contents($root.'/'.$from);
            $code = preg_replace_callback("/__DIR__\\s*\\.\\s*'(\\/[^']*)'/", static function (array $m) use ($root, $from, $to): string {
                $target = realpath($root.'/'.dirname($from).$m[1]);
                if ($target === false) {
                    return $m[0];
                }
                $fromDir = explode('/', trim(dirname($root.'/'.$to), '/'));
                $toParts = explode('/', trim($target, '/'));
                $common = 0;
                while (isset($fromDir[$common], $toParts[$common]) && $fromDir[$common] === $toParts[$common]) {
                    $common++;
                }
                $rel = str_repeat('../', count($fromDir) - $common).implode('/', array_slice($toParts, $common));

                return "__DIR__.'/".rtrim($rel, '/').(str_ends_with($m[1], '/') ? '/' : '')."'";
            }, $code);
            file_put_contents($root.'/'.$from, $code);
            if ($from !== $to) {
                @mkdir(dirname($root.'/'.$to), 0777, true);
                $sh('git mv '.escapeshellarg($from).' '.escapeshellarg($to));
            }
            $code = (string) file_get_contents($root.'/'.$to);
            $newNs = substr($row['new'], 0, (int) strrpos($row['new'], '\\'));
            $code = preg_replace('/^namespace\s+[^;]+;/m', 'namespace '.$newNs.';', $code, 1);
            $oldShort = substr($row['old'], (int) strrpos($row['old'], '\\') + 1);
            $newShort = substr($row['new'], (int) strrpos($row['new'], '\\') + 1);
            if ($oldShort !== $newShort) {
                $code = preg_replace('/^((?:final\s+|abstract\s+|readonly\s+)*(?:class|interface|trait|enum)\s+)'.$oldShort.'\b/m', '${1}'.$newShort, $code, 1);
            }
            file_put_contents($root.'/'.$to, $code);
            fwrite(STDOUT, "relocate {$from} -> {$to}\n");
        }
        // Remove directories left empty by git mv.
        $sh("find packages -depth -type d -empty -not -path '*/vendor/*' -not -path '*/node_modules/*' -delete");
        break;

    case 'strings':
        $files = explode("\n", $sh("git ls-files -- ':!plans' ':!audits' ':!planning' ':!CHANGELOG.md' ':!*.png' ':!*.svg' ':!*.lock'"));
        foreach ($files as $file) {
            $path = $root.'/'.$file;
            if ($file === '' || ! is_file($path)) {
                continue;
            }
            $code = (string) file_get_contents($path);
            if (! str_contains($code, 'Chatom\\')) {
                continue;
            }
            $orig = $code;
            // Longest first so Chatom\A\B is not clobbered by a Chatom\A prefix.
            $sorted = $rows;
            usort($sorted, static fn (array $a, array $b): int => strlen($b['old']) <=> strlen($a['old']));
            foreach ($sorted as $row) {
                if ($row['old'] === $row['new']) {
                    continue;
                }
                foreach (['\\', '\\\\'] as $sep) {
                    $old = str_replace('\\', $sep, $row['old']);
                    $new = str_replace('\\', $sep, $row['new']);
                    $code = preg_replace('/'.preg_quote($old, '/').'(?![A-Za-z0-9_])/', addcslashes($new, '\\$'), $code);
                }
            }
            if ($code !== $orig) {
                file_put_contents($path, $code);
                fwrite(STDOUT, "strings {$file}\n");
            }
        }
        break;

    case 'verify':
        // Scanned in PHP: `git grep -F` (git 2.43, PCRE \Q…\E) silently misses needles
        // containing `\E`, e.g. Chatom\Enums\… (found by the P03 design dry run).
        $bad = 0;
        $files = explode("\n", $sh("git ls-files -- ':!plans' ':!audits' ':!planning' ':!CHANGELOG.md'"));
        $texts = [];
        foreach ($files as $file) {
            if ($file !== '' && is_file($root.'/'.$file)) {
                $texts[$file] = (string) file_get_contents($root.'/'.$file);
            }
        }
        foreach ($rows as $row) {
            if ($row['old'] === $row['new']) {
                continue;
            }
            foreach ([$row['old'], str_replace('\\', '\\\\', $row['old'])] as $needle) {
                // A longer FQCN that merely starts with the needle is not a leftover.
                $re = '/'.preg_quote($needle, '/').'(?![A-Za-z0-9_])/';
                foreach ($texts as $file => $text) {
                    if (! str_contains($text, $needle)) {
                        continue;
                    }
                    foreach (explode("\n", $text) as $i => $line) {
                        if (preg_match($re, $line) === 1) {
                            fwrite(STDOUT, "LEFTOVER {$row['old']} {$file}:".($i + 1).": {$line}\n");
                            $bad++;
                        }
                    }
                }
            }
        }
        exit($bad === 0 ? 0 : 1);
}
