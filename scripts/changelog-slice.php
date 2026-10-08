#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Draft for packages/<package>/CHANGELOG.md: conventional commits that touched packages/<package>/ since a ref.
 * Usage: php scripts/changelog-slice.php <package> [--since=<git ref>]   (default: whole history)
 * Prints Keep a Changelog sections; a maintainer edits the result into the Unreleased section.
 */
$root = dirname(__DIR__);
$package = $argv[1] ?? '';

if ($package === '' || str_starts_with($package, '-') || ! is_dir($root.'/packages/'.$package)) {
    fwrite(STDERR, "usage: php scripts/changelog-slice.php <package> [--since=<ref>]\n");
    exit(2);
}
$since = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--since=')) {
        $since = substr($arg, 8);
    }
}
$range = $since !== null ? escapeshellarg($since.'..HEAD') : 'HEAD';
exec('cd '.escapeshellarg($root).' && git log --no-merges --format=%H%x09%s '.$range.' -- '.escapeshellarg('packages/'.$package.'/'), $lines, $code);

if ($code !== 0) {
    exit($code);
}
$sections = ['Added' => ['feat'], 'Fixed' => ['fix'], 'Changed' => ['refactor', 'perf'], 'Removed' => []];
$out = array_fill_keys(array_keys($sections), []);
foreach ($lines as $line) {
    [$hash, $subject] = explode("\t", $line, 2);

    if (preg_match('/^(\w+)(\([^)]*\))?(!)?: (.+)$/', $subject, $m) !== 1) {
        continue;
    }
    [$type, $breaking, $text] = [$m[1], $m[3] === '!', $m[4]];
    $section = str_starts_with(strtolower($text), 'remove') ? 'Removed' : null;
    foreach ($sections as $name => $types) {
        $section ??= in_array($type, $types, true) ? $name : null;
    }

    if ($section === null) {
        continue; // test, chore, docs, ci, build, plan: not user-visible
    }
    $out[$section][] = '- '.($breaking ? '**BREAKING** ' : '').ucfirst($text).' ('.substr($hash, 0, 8).')';
}
foreach ($out as $name => $entries) {
    if ($entries !== []) {
        echo "### {$name}\n\n".implode("\n", $entries)."\n\n";
    }
}
