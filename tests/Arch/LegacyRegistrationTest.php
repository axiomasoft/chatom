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

/**
 * Temporary seams are the classes under packages/core/src/Plugins marked "@internal Temporary seam"; each needs a row
 * with its removal owner in docs/architecture/core-boundary.md (Временные швы).
 *
 * @return list<string>
 */
function undocumentedLegacySeams(string $root): array
{
    $documentation = (string) file_get_contents($root.'/docs/architecture/core-boundary.md');
    preg_match('/^## Временные швы\n(.*?)(?=^## |\z)/ms', $documentation, $section);
    $documented = [];
    preg_match_all('/^\| `Chatom\\\\Plugins\\\\(?:[A-Za-z]+\\\\)*([A-Za-z]+)` \| [^|]+ \| (PLAN3\.P08(?:\.[0-9]+)?) \|$/m', $section[1] ?? '', $rows, PREG_SET_ORDER);
    foreach ($rows as $row) {
        $documented[] = $row[1];
    }
    $actual = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/packages/core/src/Plugins', FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file->getExtension() === 'php' && str_contains((string) file_get_contents($file->getPathname()), '@internal Temporary seam')) {
            $actual[] = $file->getBasename('.php');
        }
    }
    $problems = array_values(array_unique(array_merge(array_diff($actual, $documented), array_diff($documented, $actual))));
    sort($problems);

    return $problems;
}

test('each temporary plugin seam has a documented removal owner', function (): void {
    expect(undocumentedLegacySeams(getenv('CHATOM_LEGACY_ROOT') ?: dirname(__DIR__, 2)))->toBe([]);
});
