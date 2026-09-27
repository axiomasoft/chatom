<?php

declare(strict_types=1);

/**
 * P03 module relayout driven by artifacts/P03-design/module-map-p03.csv (normative D21 map).
 * Fork of the P02 mover (artifacts/P02-design/scripts/move-classes.php) with two changes:
 *   - `merge` rows (Reactions pilot bridges): references are redirected to the target and
 *     the bridge file is deleted instead of moved;
 *   - `imports` covers every file of a touched namespace, not only moved ones, because in
 *     P03 siblings of one old namespace scatter to different modules.
 * Rector's RenameClassRector rewrites references only (research/P02-design-rag.md E2).
 * Run from the repository root, one item at a time, in this order:
 *
 *   php <this> imports   --item=P03.1   # add explicit `use` for siblings that end up elsewhere
 *   php <this> rector    --item=P03.1   # writes var/p03/rector-P03.1.php; then run:
 *   vendor/bin/rector process --config=var/p03/rector-P03.1.php
 *   php <this> relocate  --item=P03.1   # git mv/rm + namespace/class declaration rewrite
 *   php <this> strings   --item=P03.1   # string / docs FQCN replacement (both escape forms)
 *   php <this> verify    --item=P03.1   # exit 1 if any old FQCN of the item is still referenced
 *
 * Needs nikic/php-parser ^5 (vendor/) or PHP_PARSER_AUTOLOAD=<autoload.php>.
 * Rows with action keep are ignored.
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
// Executed map (regenerated on the post-P02 tree, research/P03-design.md §4 P03.1 step 1) wins.
$mapFile = getenv('P03_MODULE_MAP') ?: (is_file($root.'/plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P03/module-map.csv')
    ? $root.'/plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P03/module-map.csv'
    : $root.'/plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P03-design/module-map-p03.csv');
if ($item === null || ! in_array($command, ['imports', 'rector', 'relocate', 'strings', 'verify'], true)) {
    fwrite(STDERR, "usage: relayout.php imports|rector|relocate|strings|verify --item=P03.N\n");
    exit(2);
}

/** @var list<array{item:string, action:string, old:string, new:string, pkg:string}> $rows */
$rows = [];
foreach (array_slice(file($mapFile, FILE_IGNORE_NEW_LINES), 1) as $line) {
    [$i, $action, $old, $new, $pkg] = str_getcsv($line);
    if ($i === $item && in_array($action, ['move', 'move+rename', 'merge'], true)) {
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
        // Namespace of every mapped type after the move (merge rows point at their target).
        $newNsOf = [];
        foreach ($rows as $row) {
            $newNsOf[$row['old']] = substr($row['new'], 0, (int) strrpos($row['new'], '\\'));
        }
        $touchedNs = [];
        foreach ($rows as $row) {
            $touchedNs[substr($row['old'], 0, (int) strrpos($row['old'], '\\'))] = true;
        }
        exec('cd '.escapeshellarg($root)." && git ls-files 'packages/*/src/*.php'", $srcFiles);
        foreach ($srcFiles as $path) {
            $code = (string) file_get_contents($root.'/'.$path);
            $fileNs = preg_match('/^namespace\s+([^;]+);/m', $code, $m) ? $m[1] : '';
            if (! isset($touchedNs[$fileNs])) {
                continue;
            }
            $own = preg_match('/^(?:final\s+|abstract\s+|readonly\s+)*(?:class|interface|trait|enum)\s+(\w+)/m', $code, $c) ? $fileNs.'\\'.$c[1] : '';
            $fileNewNs = $newNsOf[$own] ?? $fileNs;
            $collector = new class extends NodeVisitorAbstract {
                /** @var array<string, true> */
                public array $unqualified = [];

                public function enterNode(Node $node)
                {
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
                if ($ns !== $fileNs || $fq === $own || $locate($fq) === null) {
                    continue;
                }
                $siblingNewNs = $newNsOf[$fq] ?? $ns;
                if ($siblingNewNs !== $fileNewNs && ! preg_match('/^use\s+'.preg_quote($fq, '/').';/m', $code)) {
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
        @mkdir($root.'/var/p03', 0777, true);
        $renames = [];
        foreach ($rows as $row) {
            if ($row['old'] !== $row['new']) {
                $renames[$row['old']] = $row['new'];
            }
        }
        ksort($renames);
        file_put_contents($root."/var/p03/rename-{$item}.php", "<?php\n\nreturn ".var_export($renames, true).";\n");
        file_put_contents($root."/var/p03/rector-{$item}.php", <<<PHP
            <?php

            declare(strict_types=1);

            use Rector\\Config\\RectorConfig;
            use Rector\\Renaming\\Rector\\Name\\RenameClassRector;

            return RectorConfig::configure()
                ->withPaths([__DIR__.'/../../packages', __DIR__.'/../../tests', __DIR__.'/../../scripts'])
                ->withSkip([__DIR__.'/../../packages/*/vendor', __DIR__.'/../../tests/Arch/fixtures', __DIR__.'/../../tests/Arch/__snapshots__'])
                ->withConfiguredRule(RenameClassRector::class, require __DIR__.'/rename-{$item}.php');

            PHP);
        fwrite(STDOUT, sprintf("wrote var/p03/rector-%s.php (%d renames)\n", $item, count($renames)));
        break;

    case 'relocate':
        foreach ($rows as $row) {
            if ($row['action'] === 'merge') {
                $bridge = $locate($row['old']);
                if ($bridge !== null) {
                    $sh('git rm -q -f '.escapeshellarg($bridge));
                    fwrite(STDOUT, "merge: removed bridge {$bridge}\n");
                }
                continue;
            }
            $from = $locate($row['old']) ?? $locate($row['new']);
            $to = $targetPath($row['new'], $row['pkg']);
            if ($from === null) {
                fwrite(STDERR, "cannot locate {$row['old']}\n");
                exit(1);
            }
            // __DIR__-relative paths (routes, migrations, stubs, contracts) must keep pointing
            // at the same directory after the file changes depth: `__DIR__.'/../x'`,
            // `__DIR__."/../x/{$v}"` and `dirname(__DIR__, N)` are rewritten by depth delta.
            $code = (string) file_get_contents($root.'/'.$from);
            $fromParts = explode('/', trim(dirname($from), '/'));
            $toParts = explode('/', trim(dirname($to), '/'));
            $relTo = static function (array $target) use ($toParts): string {
                $common = 0;
                while (isset($toParts[$common], $target[$common]) && $toParts[$common] === $target[$common]) {
                    $common++;
                }

                return rtrim(str_repeat('/..', count($toParts) - $common).'/'.implode('/', array_slice($target, $common)), '/');
            };
            $code = preg_replace_callback('/__DIR__(\s*\.\s*)([\'"])((?:\/\.\.)+)(?=\/|\2)/', static function (array $m) use ($fromParts, $relTo): string {
                $up = substr_count($m[3], '/..');
                $target = array_slice($fromParts, 0, count($fromParts) - $up);

                return '__DIR__'.$m[1].$m[2].$relTo($target);
            }, $code);
            $code = preg_replace_callback('/dirname\(__DIR__,\s*(\d+)\)/', static function (array $m) use ($fromParts, $toParts): string {
                $target = array_slice($fromParts, 0, count($fromParts) - (int) $m[1]);
                if (array_slice($toParts, 0, count($target)) !== $target) {
                    fwrite(STDERR, "dirname(__DIR__) target is not an ancestor of the new location\n");
                    exit(1);
                }

                return 'dirname(__DIR__, '.(count($toParts) - count($target)).')';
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
        // Source-file paths quoted in text (claim fixtures, docs links) follow their class.
        $oldPathOf = static function (string $fqcn): string {
            $roots = ['Chatom\\Forum\\' => 'forum', 'Chatom\\Poll\\' => 'poll', 'Chatom\\Voice\\' => 'voice',
                'Chatom\\Attachments\\' => 'attachments', 'Chatom\\Webhooks\\' => 'webhooks',
                'Chatom\\Broadcasting\\' => 'broadcasting', 'Chatom\\Presence\\' => 'presence',
                'Chatom\\Search\\' => 'search', 'Chatom\\Testkit\\' => 'testkit'];
            foreach ($roots as $prefix => $dir) {
                if (str_starts_with($fqcn, $prefix)) {
                    return 'packages/'.$dir.'/src/'.str_replace('\\', '/', substr($fqcn, strlen($prefix))).'.php';
                }
            }

            return 'packages/core/src/'.str_replace('\\', '/', substr($fqcn, strlen('Chatom\\'))).'.php';
        };
        $pathPairs = [];
        foreach ($rows as $row) {
            if ($row['action'] !== 'merge') {
                $pathPairs[$oldPathOf($row['old'])] = $targetPath($row['new'], $row['pkg']);
            }
        }
        $files = explode("\n", $sh("git ls-files -- ':!plans' ':!audits' ':!planning' ':!CHANGELOG.md' ':!*.png' ':!*.svg' ':!*.lock'"));
        foreach ($files as $file) {
            $path = $root.'/'.$file;
            if ($file === '' || ! is_file($path)) {
                continue;
            }
            $code = (string) file_get_contents($path);
            $orig = $code;
            foreach ($pathPairs as $from => $to) {
                if ($from !== $to && str_contains($code, $from)) {
                    $code = preg_replace('/'.preg_quote($from, '/').'(?![A-Za-z0-9_])/', addcslashes($to, '\\$'), $code);
                }
            }
            if (! str_contains($code, 'Chatom\\')) {
                if ($code !== $orig) {
                    file_put_contents($path, $code);
                    fwrite(STDOUT, "strings {$file}\n");
                }
                continue;
            }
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
