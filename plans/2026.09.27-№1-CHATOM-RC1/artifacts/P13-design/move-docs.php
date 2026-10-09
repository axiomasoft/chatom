#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * One-shot P13.1 IA move (design tool, not shipped). Usage:
 *   php move-docs.php <repo-root> <move-map.json>
 * 1) relative .md links in every docs page become absolute site links;
 * 2) git mv / git rm per map;
 * 3) absolute site links to moved pages are rewritten, links to deleted pages are unlinked (reported);
 * 4) repo-path mentions (docs/<old>.md) are rewritten in tracked non-docs files:
 *    tests/, scripts/ and docs pages get the published path (docs/packages/<p>/...), everything else the source path.
 * Prints a JSON report. Run sync-package-docs.php afterwards.
 */
[$self, $root, $mapFile] = $argv + [null, null, null];

if ($root === null || $mapFile === null) {
    fwrite(STDERR, "usage: php move-docs.php <repo-root> <move-map.json>\n");
    exit(2);
}
$root = rtrim((string) realpath($root), '/');
$map = json_decode((string) file_get_contents($mapFile), true, 512, JSON_THROW_ON_ERROR)['moves'];

$sitePath = static function (string $repoPath): string {
    if (preg_match('#^packages/([^/]+)/docs/(.+)\.md$#', $repoPath, $m) === 1) {
        return '/packages/'.$m[1].'/'.($m[2] === 'index' ? '' : $m[2]);
    }
    $rel = substr($repoPath, strlen('docs/'), -3);

    return '/'.(str_ends_with($rel, '/index') ? substr($rel, 0, -5) : $rel);
};
$publishedPath = static fn (string $repoPath): string => preg_replace('#^packages/([^/]+)/docs/#', 'docs/packages/$1/', $repoPath) ?? $repoPath;

$pages = static function () use ($root): array {
    $out = [];
    foreach ([$root.'/docs', ...glob($root.'/packages/*/docs', GLOB_ONLYDIR) ?: []] as $dir) {
        if (! is_dir($dir)) {
            continue;
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $p = $f->getPathname();

            if ($f->getExtension() === 'md' && ! str_contains($p, '/node_modules/') && ! str_contains($p, '/.vitepress/') && ! str_starts_with($p, $root.'/docs/packages/')) {
                $out[] = $p;
            }
        }
    }
    sort($out);

    return $out;
};
$linkRe = '/\]\(([^)\s]+)((?:\s+"[^"]*")?)\)/';
$report = ['relative_normalized' => 0, 'links_rewritten' => 0, 'unlinked' => [], 'moved' => [], 'deleted' => [], 'text_updated' => []];

// 1) relative -> absolute
foreach ($pages() as $file) {
    $src = (string) file_get_contents($file);
    $new = preg_replace_callback($linkRe, static function (array $m) use ($file, $root, &$report): string {
        [$href, $anchor] = array_pad(explode('#', $m[1], 2), 2, null);

        if ($href === '' || str_starts_with($href, '/') || preg_match('#^[a-z]+:#', $href) === 1) {
            return $m[0];
        }
        $target = dirname($file).'/'.$href;
        $parts = [];
        foreach (explode('/', $target) as $seg) {
            if ($seg === '..') {
                array_pop($parts);
            } elseif ($seg !== '.' && $seg !== '') {
                $parts[] = $seg;
            }
        }
        $abs = '/'.implode('/', $parts);
        $md = is_file($abs) && str_ends_with($abs, '.md') ? $abs : (is_file($abs.'.md') ? $abs.'.md' : null);

        if ($md === null || ! str_starts_with($md, $root.'/docs/')) {
            return $m[0];
        }
        $rel = substr($md, strlen($root.'/docs/'), -3);
        $rel = $rel === 'index' ? '' : (str_ends_with($rel, '/index') ? substr($rel, 0, -5) : $rel);
        $report['relative_normalized']++;

        return '](/'.$rel.($anchor !== null ? '#'.$anchor : '').$m[2].')';
    }, $src) ?? $src;

    if ($new !== $src) {
        file_put_contents($file, $new);
    }
}

// 2) move / delete
$siteMap = [];
foreach ($map as $old => $new) {
    $siteMap[$sitePath($old)] = $new === null ? null : $sitePath($new);

    if ($new === null) {
        exec('cd '.escapeshellarg($root).' && git rm -q '.escapeshellarg($old), $o, $code);
        $report['deleted'][] = $old;
    } else {
        @mkdir(dirname($root.'/'.$new), 0755, true);
        exec('cd '.escapeshellarg($root).' && git mv '.escapeshellarg($old).' '.escapeshellarg($new), $o, $code);
        $report['moved'][] = "{$old} -> {$new}";
    }

    if ($code !== 0) {
        fwrite(STDERR, "git failed for {$old}\n");
        exit(1);
    }
}

// 3) absolute links
foreach ($pages() as $file) {
    $src = (string) file_get_contents($file);
    $new = preg_replace_callback('/\[([^\]]*)\]\((\/[^)\s#]*)(#[^)\s]*)?((?:\s+"[^"]*")?)\)/', static function (array $m) use ($siteMap, $file, $root, &$report): string {
        $path = preg_replace('/\.(md|html)$/', '', $m[2]) ?? $m[2];
        $path = $path !== '/' ? rtrim($path, '/') : $path;
        $key = array_key_exists($path, $siteMap) ? $path : (array_key_exists($path.'/index', $siteMap) ? $path.'/index' : null);

        if ($key === null) {
            return $m[0];
        }

        if ($siteMap[$key] === null) {
            $report['unlinked'][] = substr($file, strlen($root) + 1).': '.$m[0];

            return $m[1];
        }
        $report['links_rewritten']++;

        return '['.$m[1].']('.$siteMap[$key].($m[3] ?? '').$m[4].')';
    }, $src) ?? $src;
    // frontmatter `link: /path` (home page hero/features)
    $new = preg_replace_callback('/^(\s*link:\s*)(\/[^\s#]*)(#\S*)?$/m', static function (array $m) use ($siteMap, &$report): string {
        $path = $m[2] !== '/' ? rtrim($m[2], '/') : $m[2];

        if (! array_key_exists($path, $siteMap) || $siteMap[$path] === null) {
            return $m[0];
        }
        $report['links_rewritten']++;

        return $m[1].$siteMap[$path].($m[3] ?? '');
    }, $new) ?? $new;

    if ($new !== $src) {
        file_put_contents($file, $new);
    }
}

// 4) repo-path mentions outside the docs tree
foreach ($map as $old => $new) {
    exec('cd '.escapeshellarg($root).' && git grep -l -F '.escapeshellarg($old).' -- . ":!plans" ":!docs/packages" ":!**/node_modules/**" ":!**/vendor/**" ":!**/dist/**"', $files);
    foreach (array_unique($files) as $rel) {
        $path = $root.'/'.$rel;
        $replacement = $new === null ? $old : ((preg_match('#^(tests|scripts|docs)/|^packages/[^/]+/docs/#', $rel) === 1) ? $publishedPath($new) : $new);

        if ($new === null) {
            $report['text_updated'][] = "{$rel}: still mentions deleted {$old} (manual)";

            continue;
        }
        file_put_contents($path, str_replace($old, $replacement, (string) file_get_contents($path)));
        $report['text_updated'][] = "{$rel}: {$old} -> {$replacement}";
    }
    $files = [];
}

fwrite(STDOUT, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
