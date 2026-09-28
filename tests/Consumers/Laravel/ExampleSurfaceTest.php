<?php

declare(strict_types=1);

use Chatom\Tests\Arch\Support\ApiSurface;

test('the Laravel comments example uses only documented public seams', function (): void {
    $root = dirname(__DIR__, 3);
    $surface = ApiSurface::fromRoot($root);
    $baselinePath = $root.'/tests/Arch/api-classification-baseline.json';
    $baseline = is_file($baselinePath)
        ? json_decode((string) file_get_contents($baselinePath), true, flags: JSON_THROW_ON_ERROR)['violations']
        : [];
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root.'/examples', FilesystemIterator::SKIP_DOTS),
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
            $import = ltrim(explode(' as ', $import)[0], '\\');

            if (! str_starts_with($import, 'Chatom\\')) {
                continue;
            }

            $chatomImports++;

            $ok = ! ApiSurface::isInternal($import)
                && ($surface->classify($import)['layer'] !== 'none'
                    || in_array('R2 '.$import.' unclassified', $baseline, true));

            if (! $ok) {
                throw new RuntimeException("{$file->getPathname()} imports unclassified/internal {$import}");
            }
        }
    }

    expect($scanned)->toBeGreaterThan(0)
        ->and($chatomImports)->toBeGreaterThan(0);
});
