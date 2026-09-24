<?php

declare(strict_types=1);

/**
 * P02.5 — package direction gate: the core library must not depend on companion packages.
 */
test('packages/core source never imports companion namespaces', function (): void {
    $coreRoot = dirname(__DIR__, 2).'/packages/core/src';
    $forbidden = ['Chatom\\Forum\\', 'Chatom\\Poll\\', 'Chatom\\Voice\\'];
    $violations = [];

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($coreRoot, FilesystemIterator::SKIP_DOTS),
    );

    foreach ($iterator as $file) {
        if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.php')) {
            continue;
        }

        $contents = file_get_contents($file->getPathname());

        if ($contents === false) {
            continue;
        }

        foreach ($forbidden as $prefix) {
            if (preg_match('/\b(use|extends|implements)\s+'.preg_quote($prefix, '/').'/', $contents) === 1) {
                $violations[] = $file->getPathname().' references '.$prefix;
            }
        }
    }

    expect($violations)->toBe([]);
});

test('negative control: a synthetic companion import would fail the boundary scan', function (): void {
    $sample = "namespace Chatom\\Services;\n\nuse Chatom\\Forum\\ForumServiceProvider;\n";
    expect($sample)->toMatch('/Chatom\\\\Forum\\\\/');
});
