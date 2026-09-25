<?php

declare(strict_types=1);

test('the Laravel comments example uses only documented public seams', function (): void {
    $root = dirname(__DIR__, 3);
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root.'/examples/laravel-comments', FilesystemIterator::SKIP_DOTS),
    );

    $forbidden = [
        'Chatom\\Support\\',
        'Chatom\\Pipeline\\',
        'Chatom\\Repositories\\',
        'Chatom\\Schema\\',
        'Chatom\\Configuration\\',
        'Chatom\\Http\\',
        'Chatom\\Diagnostics\\',
        'Chatom\\Jobs\\',
        'Chatom\\Console\\',
        'Chatom\\Repair\\',
    ];

    $allowedRoots = [
        'Chatom\\Contracts\\',
        'Chatom\\Facades\\',
        'Chatom\\Data\\',
        'Chatom\\Enums\\',
        'Chatom\\Panels\\',
        'Chatom\\Exceptions\\',
        'Chatom\\Models\\',
        'Chatom\\Policies\\',
        'Chatom\\ChatManager',
    ];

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

            foreach ($forbidden as $prefix) {
                if (str_starts_with($import, $prefix)) {
                    throw new RuntimeException("forbidden chatom import [{$import}] in {$file->getPathname()}");
                }
            }

            $ok = false;
            foreach ($allowedRoots as $prefix) {
                if ($import === $prefix || str_starts_with($import, $prefix)) {
                    $ok = true;

                    break;
                }
            }

            if (! $ok) {
                throw new RuntimeException("unexpected chatom import [{$import}] in {$file->getPathname()}");
            }
        }
    }

    expect($scanned)->toBeGreaterThan(0)
        ->and($chatomImports)->toBeGreaterThan(0);
});
