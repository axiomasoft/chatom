<?php

declare(strict_types=1);

const NULLABLE_TOGGLES = [
    'chatom-forum.moderation.new_member_trust_level',
    'chatom-forum.moderation.content_limits.max_links',
    'chatom-forum.moderation.content_limits.max_mentions',
];

const ZERO_IS_STRICTEST = [
    'chatom-webhooks.max_redirects',
];

/**
 * Numeric maps are limits too: attachment bounds must not evade the scalar/list gate.
 *
 * @param  list<string>  $schemaFiles
 * @param  list<string>  $nullableToggles
 * @param  list<string>  $zeroIsStrictest
 * @return list<string>
 */
function unsafeDefaultsViolations(array $schemaFiles, array $nullableToggles, array $zeroIsStrictest = []): array
{
    $out = [];
    foreach ($schemaFiles as $file) {
        foreach (json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR)['keys'] as $key) {
            $type = $key['type'];

            if (in_array($type, ['int', 'float', '?int', 'list<int>', 'map<string,int>'], true)
                && (! isset($key['min'], $key['max']) || $key['max'] < $key['min'])) {
                $out[] = "{$key['path']}: numeric setting without a [min, max] range";
            }

            if (in_array($type, ['int', 'float', 'list<int>', 'map<string,int>'], true)
                && isset($key['min']) && $key['min'] <= 0 && str_contains($key['path'], 'max_')
                && ! in_array($key['path'], $zeroIsStrictest, true)) {
                $out[] = "{$key['path']}: a max_* limit must not accept 0";
            }

            if ($type === '?int' && ! in_array($key['path'], $nullableToggles, true)) {
                $out[] = "{$key['path']}: nullable number is not a declared policy toggle";
            }

            if ($type === 'bool' && str_contains($key['path'], 'unsafe') && empty($key['unsafe'])
                && ! str_ends_with($key['path'], 'unsafe.allow_in_production')) {
                $out[] = "{$key['path']}: unsafe_* flag must be read with unsafeBool()";
            }

            if (! empty($key['unsafe']) && ($key['default'] ?? null) !== false) {
                $out[] = "{$key['path']}: unsafe flag must default to false";
            }
        }
    }
    sort($out);

    return $out;
}

it('keeps every numeric setting bounded', function (): void {
    $files = [...glob(dirname(__DIR__, 2).'/packages/*/resources/contracts/config-schema.json') ?: [], ...glob(dirname(__DIR__, 2).'/packages/core/modules/*/resources/contracts/config-schema.json') ?: []];
    expect($files)->not->toBeEmpty()
        ->and(unsafeDefaultsViolations($files, NULLABLE_TOGGLES, ZERO_IS_STRICTEST))->toBe([]);
});

it('detects each violation class (negative control)', function (): void {
    expect(unsafeDefaultsViolations([__DIR__.'/fixtures/safety/config-schema.json'], []))->toBe([
        'demo.a.max_items: a max_* limit must not accept 0',
        'demo.b.count: numeric setting without a [min, max] range',
        'demo.c.max_links: nullable number is not a declared policy toggle',
        'demo.d.unsafe_off: unsafe_* flag must be read with unsafeBool()',
        'demo.e.unsafe_unbounded: unsafe flag must default to false',
    ]);
});
