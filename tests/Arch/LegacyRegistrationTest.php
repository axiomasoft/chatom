<?php

declare(strict_types=1);

/**
 * Companion code writes chatom.* configuration only through LegacyRegistration.
 */
/** @return list<string> */
function foreignConfigWrites(string $root): array
{
    $hits = [];
    foreach (glob($root.'/packages/*/src', GLOB_ONLYDIR) ?: [] as $src) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->getExtension() !== 'php' || str_ends_with($file->getPathname(), 'Plugins/LegacyRegistration.php')) {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());

            if (preg_match('/(->set\(|config\(\[|Config::set\()\s*[\'"]chatom\./', $code) === 1) {
                $hits[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }
    }
    sort($hits);

    return $hits;
}

test('only LegacyRegistration writes core chatom.* configuration', function (): void {
    expect(foreignConfigWrites(dirname(__DIR__, 2)))->toBe([]);
});

test('negative control: a direct chatom.* write is reported', function (): void {
    expect(foreignConfigWrites(__DIR__.'/fixtures/legacy-registration'))
        ->toBe(['packages/poll/src/Leaks.php']);
});
