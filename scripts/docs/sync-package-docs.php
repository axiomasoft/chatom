#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Publishes package-owned docs (packages/<package>/docs/**.md) into the site at docs/packages/<package>/
 * and writes the matching sidebar to docs/.vitepress/packages.generated.json.
 * Usage: php scripts/docs/sync-package-docs.php [--check]  (--check: no write, exit 1 on drift)
 */
use Chatom\Tests\Arch\Support\OwnersCatalogue;

require dirname(__DIR__, 2).'/vendor/autoload.php';

function chatomSyncRoot(): string
{
    return dirname(__DIR__, 2);
}

/**
 * @return array<string, string> published repo-relative path => content
 */
function chatomSyncExpected(string $root): array
{
    $expected = [];
    $sidebar = [];
    // The docs paths of the ownership catalogue, by unit: the site keeps one section per unit.
    foreach (OwnersCatalogue::fromRoot($root)->directories('docs') as $package => $docsDir) {
        $source = substr($docsDir, strlen($root) + 1);
        $pages = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($docsDir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'md') {
                $pages[] = substr($file->getPathname(), strlen($docsDir) + 1);
            }
        }
        usort($pages, static fn (string $a, string $b): int => [$a !== 'index.md', $a] <=> [$b !== 'index.md', $b]);

        if ($pages === []) {
            continue;
        }
        $items = [];
        $groupTitle = $package;
        foreach ($pages as $rel) {
            $content = (string) file_get_contents($docsDir.'/'.$rel);
            $title = chatomSyncTitle($content) ?? $rel;
            $link = '/packages/'.$package.'/'.($rel === 'index.md' ? '' : substr($rel, 0, -3));

            if ($rel === 'index.md') {
                $groupTitle = $title;
            }
            $items[] = ['text' => $title, 'link' => $link];
            $expected['docs/packages/'.$package.'/'.$rel] = chatomSyncStamp($content, $source.'/'.$rel);
        }
        $sidebar[] = ['text' => $groupTitle, 'collapsed' => true, 'items' => $items];
    }
    $expected['docs/.vitepress/packages.generated.json'] = json_encode($sidebar, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";

    return $expected;
}

function chatomSyncTitle(string $source): ?string
{
    if (preg_match('/\A---\n(.*?)\n---\n/s', $source, $front) === 1 && preg_match('/^title:\s*(.+)$/m', $front[1], $t) === 1) {
        return trim($t[1], " \t'\"");
    }

    return preg_match('/^# (.+)$/m', $source, $h) === 1 ? trim($h[1]) : null;
}

function chatomSyncStamp(string $source, string $from): string
{
    $stamp = "<!-- Generated from {$from} by scripts/docs/sync-package-docs.php. Edit the source. -->\n";

    if (preg_match('/\A---\n.*?\n---\n/s', $source, $front) === 1) {
        return $front[0].$stamp.substr($source, strlen($front[0]));
    }

    return $stamp.$source;
}

/**
 * @return list<string> repo-relative files currently published
 */
function chatomSyncPublished(string $root): array
{
    $out = [];
    $dir = $root.'/docs/packages';

    if (is_dir($dir)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $out[] = substr($file->getPathname(), strlen($root) + 1);
        }
    }

    if (is_file($root.'/docs/.vitepress/packages.generated.json')) {
        $out[] = 'docs/.vitepress/packages.generated.json';
    }
    sort($out);

    return $out;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['argv'][0] ?? '') === __FILE__) {
    $root = chatomSyncRoot();
    $check = in_array('--check', $argv, true);
    $expected = chatomSyncExpected($root);
    $errors = [];

    foreach (chatomSyncPublished($root) as $path) {
        if (! isset($expected[$path])) {
            $check ? $errors[] = "stale published file {$path}" : unlink($root.'/'.$path);
        }
    }
    foreach ($expected as $path => $content) {
        $current = is_file($root.'/'.$path) ? (string) file_get_contents($root.'/'.$path) : null;

        if ($current === $content) {
            continue;
        }

        if ($check) {
            $errors[] = "drifted {$path}; run composer docs:sync";

            continue;
        }
        @mkdir(dirname($root.'/'.$path), 0755, true);
        file_put_contents($root.'/'.$path, $content);
    }
    fwrite(STDOUT, json_encode(['ok' => $errors === [], 'published' => count($expected) - 1, 'errors' => $errors], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    exit($errors === [] ? 0 : 1);
}
