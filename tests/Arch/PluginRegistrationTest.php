<?php

declare(strict_types=1);
use Chatom\ChatManager;
use Chatom\Documents\NodeDefinition;

/**
 * Only core code may write chatom.* configuration.
 */
/** @return list<string> */
function foreignConfigWrites(string $root): array
{
    $hits = [];
    foreach ([...glob($root.'/packages/*/src', GLOB_ONLYDIR) ?: [], ...glob($root.'/packages/core/modules/*/src', GLOB_ONLYDIR) ?: []] as $src) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->getExtension() !== 'php' || str_starts_with($src, $root.'/packages/core/')) {
                continue;
            }

            // The test harness lists the modules a test application runs: the one chatom.* write outside core.
            if ($file->getPathname() === $root.'/packages/testkit/src/PackageTestCase.php') {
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

test('only core writes chatom.* configuration', function (): void {
    expect(foreignConfigWrites(getenv('CHATOM_PLUGIN_ROOT') ?: dirname(__DIR__, 2)))->toBe([]);
});

test('negative control: a direct chatom.* write is reported', function (): void {
    expect(foreignConfigWrites(__DIR__.'/fixtures/plugin-registration'))
        ->toBe(['packages/poll/src/Leaks.php']);
});

test('the retired registration bridge and manager extension method are absent', function (): void {
    $root = dirname(__DIR__, 2).'/packages/core/src';

    expect(is_file($root.'/Plugins/'.'Legacy'.'Registration.php'))->toBeFalse()
        ->and(is_file($root.'/Plugins/Internal/'.'Legacy'.'Bridge.php'))->toBeFalse()
        ->and(is_dir($root.'/Plugins/Legacy'))->toBeFalse()
        ->and(method_exists(ChatManager::class, 'extend'))->toBeFalse()
        ->and(method_exists(NodeDefinition::class, 'from'.'LegacyArray'))->toBeFalse();
});
