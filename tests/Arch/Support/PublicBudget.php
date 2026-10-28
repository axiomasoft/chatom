<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Support;

require_once dirname(__DIR__, 3).'/scripts/release/surface-diff.php';

/** Necessity records explain additions; they can never waive a compatibility break. */
final class PublicBudget
{
    public static function violations(array $base, array $candidate, array $records, string $root): array
    {
        $errors = [];
        $expected = [];
        foreach ($candidate as $package => $manifest) {
            foreach (\sdPublicAdditions($base[$package] ?? [], $manifest) as $identity => $addition) {
                $expected[$package.'|'.$identity] = $addition;
            }
            foreach ($base[$package]['types'] ?? [] as $symbol => $type) {
                if (isset($manifest['types'][$symbol]) && \sdPublicCategory($symbol, $type) !== \sdPublicCategory($symbol, $manifest['types'][$symbol])) {
                    $errors[] = 'category changed: '.$package.'|'.$symbol;
                }
            }
        }
        $seen = [];
        foreach ($records as $record) {
            $key = ($record['package'] ?? '').'|'.($record['manifest_symbol'] ?? '');
            if (isset($seen[$key])) {
                $errors[] = 'duplicate: '.$key;
            }
            $seen[$key] = true;
            if (! isset($expected[$key])) {
                $errors[] = 'stale: '.$key;
                continue;
            }
            $addition = $expected[$key];
            foreach (['category', 'caller', 'owning_package', 'why_existing_api_cannot_serve', 'why_internal_is_insufficient', 'alternative_considered', 'evolution_strategy', 'compatibility', 'compatibility_test', 'decision_reference'] as $field) {
                if (! is_string($record[$field] ?? null) || trim($record[$field]) === '') {
                    $errors[] = 'missing '.$field.': '.$key;
                }
            }
            if (! in_array($addition['category'], ['api', 'spi.call', 'spi.implement', 'wire', 'testing'], true) || ($record['category'] ?? null) !== $addition['category'] || ($record['owning_package'] ?? null) !== $record['package'] || ($record['symbol'] ?? null) !== $addition['symbol'] || ($record['manifest'] ?? null) !== 'packages/'.$record['package'].'/resources/contracts/php-api.json') {
                $errors[] = 'identity/category mismatch: '.$key;
            }
            $members = $record['members'] ?? [];
            sort($members);
            if ($members !== $addition['members']) {
                $errors[] = 'member list mismatch: '.$key;
            }
            foreach (['caller', 'compatibility_test'] as $field) {
                [$path, $selector] = array_pad(explode('::', $record[$field] ?? '', 2), 2, null);
                $file = $root.'/'.$path;
                if ($path === '' || str_contains($path, '..') || ! is_file($file) || ($selector !== null && ! str_contains((string) file_get_contents($file), $selector))) {
                    $errors[] = 'unresolved '.$field.': '.$key;
                }
            }
            $source = $record['introduced_source'] ?? [];
            $path = $source['path'] ?? '';
            $lines = is_file($root.'/'.$path) ? file($root.'/'.$path) : [];
            $synthetic = str_starts_with($addition['symbol'], 'Chatom\\Tests\\Fixtures\\Api\\') && $path === 'tests/Fixtures/Api/PublicBudgetFixture.php';
            if ((! $synthetic && ! str_starts_with($path, 'packages/'.$record['package'].'/')) || ($source['start_line'] ?? 0) < 1 || ($source['end_line'] ?? 0) < ($source['start_line'] ?? 1) || ($source['end_line'] ?? PHP_INT_MAX) > count($lines)) {
                $errors[] = 'invalid source range: '.$key;
            }
            if ($addition['compatibility'] === 'breaking') {
                $errors[] = 'required Implement method is breaking: '.$key;
            }
        }
        foreach (array_diff_key($expected, $seen) as $key => $_) {
            $errors[] = 'missing record: '.$key;
        }
        sort($errors);
        return $errors;
    }
}
