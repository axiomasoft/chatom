<?php

declare(strict_types=1);

use Chatom\Tests\Arch\Support\ApiSurface;

const API_BASELINE = __DIR__.'/api-classification-baseline.json';

/** @return list<string> */
function apiBaseline(): array
{
    if (! is_file(API_BASELINE)) {
        return [];
    }
    $json = json_decode((string) file_get_contents(API_BASELINE), true, flags: JSON_THROW_ON_ERROR);

    return $json['violations'];
}

it('classifies every public type and leaks nothing across layers or packages', function (): void {
    $current = ApiSurface::fromRoot(dirname(__DIR__, 2))->violations();

    if (getenv('CHATOM_UPDATE_API_BASELINE') === '1') {
        $grown = array_values(array_diff($current, apiBaseline()));
        // Shrink-only: the first write creates the file; afterwards a new violation is fixed, never baselined.
        expect(is_file(API_BASELINE) ? $grown : [])->toBe([]);
        file_put_contents(API_BASELINE, json_encode(
            ['schema' => 'chatom.api-baseline/1', 'violations' => $current],
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
        )."\n");

        return;
    }

    $baseline = apiBaseline();
    expect(array_values(array_diff($current, $baseline)))->toBe([])      // new violations
        ->and(array_values(array_diff($baseline, $current)))->toBe([]); // stale baseline lines
});

it('reports every rule on the negative fixtures', function (): void {
    $root = __DIR__.'/fixtures/api';
    $prefix = 'Chatom\\Tests\\Fixtures\\Api\\';
    spl_autoload_register(static function (string $class) use ($root, $prefix): void {
        foreach ([$prefix.'Forum\\' => $root.'/packages/forum/src/', $prefix => $root.'/packages/core/src/'] as $ns => $dir) {
            if (str_starts_with($class, $ns)) {
                $file = $dir.str_replace('\\', '/', substr($class, strlen($ns))).'.php';

                if (is_file($file)) {
                    require_once $file;
                }

                return;
            }
        }
    });
    $surface = new ApiSurface($root, ['core' => $root.'/packages/core/src', 'forum' => $root.'/packages/forum/src'], $prefix);

    expect($surface->violations())->toBe(file($root.'/expected-violations.txt', FILE_IGNORE_NEW_LINES));
});
