<?php

declare(strict_types=1);

test('the Laravel comments example uses only documented public seams', function (): void {
    $root = dirname(__DIR__, 3);
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root.'/examples/laravel-comments', FilesystemIterator::SKIP_DOTS),
    );

    $scanned = 0;
    $chatomImports = 0;

    foreach ($files as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $scanned++;
        $code = (string) file_get_contents($file->getPathname());
        preg_match_all('/^use ([^;]+);/m', $code, $matches);

        foreach ($matches[1] as $import) {
            $import = ltrim($import, '\\');

            if (! str_starts_with($import, 'Chatom\\')) {
                continue;
            }

            $chatomImports++;

            // D21: everything outside a module's Internal namespace is a public seam.
            $ok = ! str_contains($import, '\\Internal\\');

            if (! $ok) {
                throw new RuntimeException("internal chatom import [{$import}] in {$file->getPathname()}");
            }
        }
    }

    expect($scanned)->toBeGreaterThan(0)
        ->and($chatomImports)->toBeGreaterThan(0);
});
