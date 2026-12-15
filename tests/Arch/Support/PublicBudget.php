<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Support;

use function sdNormalizePhpApiManifest;
use function sdPublicAdditions;
use function sdPublicCategory;

require_once dirname(__DIR__, 3).'/scripts/release/surface-diff.php';

/** Necessity records explain additions; they can never waive a compatibility break. */
final class PublicBudget
{
    /** A path is evidence only when its executable code refers to the addition. */
    public static function references(string $file, array $record): bool
    {
        $identity = explode('/', $record['manifest_symbol']);

        if (($identity[1] ?? '') !== 'types') {
            return true;
        }
        $symbol = $identity[2];
        $short = substr($symbol, strrpos($symbol, '\\') + 1);
        $code = '';
        foreach (token_get_all((string) file_get_contents($file)) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }

        // An import alone does not call, implement, construct or inspect a type.
        if (preg_match('/^use\s+'.preg_quote($symbol, '/').'\s+as\s+(\w+)\s*;/m', $code, $alias)) {
            $short = $alias[1];
        }
        $code = preg_replace('/^use\s+[^;]+;/m', '', $code);

        if (! preg_match('/(?<![a-zA-Z0-9_])'.preg_quote($short, '/').'(?![a-zA-Z0-9_])/', $code)) {
            return false;
        }

        if (! isset($identity[4])) {
            return true;
        }
        $member = preg_quote($identity[4], '/');

        // Named constructor arguments, property/enum reads and calls (including data-driven calls).
        return preg_match('/(?:->|::)\s*'.$member.'\b|\b'.$member.'\s*:|[\'\"]'.$member.'[\'\"]/', $code) === 1;
    }

    /** A fixture can carry the direct reference when the named test actually exercises that fixture. */
    public static function supportedReference(string $file, string $support, array $record): bool
    {
        if (! is_file($support)) {
            return false;
        }
        $source = (string) file_get_contents($support);

        if (! self::references($support, $record)) {
            $parts = explode('/', $record['manifest_symbol']);
            $dynamic = isset($parts[4]) && self::references($support, ['manifest_symbol' => '/types/'.$parts[2]])
                && preg_match('/->\$\w+\(/', $source) === 1
                && str_contains((string) file_get_contents($file), "'".$parts[4]."'");

            if (! $dynamic) {
                return false;
            }
        }
        preg_match('/\bnamespace\s+([^;]+);/', $source, $namespace);
        preg_match_all('/\b(?:class|interface|trait|enum)\s+(\w+)/', $source, $types);
        foreach ($types[1] as $type) {
            if (self::references($file, ['manifest_symbol' => '/types/'.($namespace[1] ?? '').'\\'.$type])) {
                return true;
            }
        }

        return false;
    }

    public static function violations(array $base, array $candidate, array $records, string $root): array
    {
        $errors = [];
        $expected = [];
        foreach ($candidate as $package => $manifest) {
            $normalizedBase = sdNormalizePhpApiManifest($base[$package] ?? []);
            $normalizedManifest = sdNormalizePhpApiManifest($manifest);
            foreach (sdPublicAdditions($base[$package] ?? [], $manifest) as $identity => $addition) {
                $expected[$package.'|'.$identity] = $addition;
            }
            foreach ($normalizedBase['types'] ?? [] as $symbol => $type) {
                if (isset($normalizedManifest['types'][$symbol]) && sdPublicCategory($symbol, $type) !== sdPublicCategory($symbol, $normalizedManifest['types'][$symbol])) {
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
                } elseif (! self::references($file, $record)) {
                    $support = $record[$field.'_support'] ?? '';

                    if ($support === '' || str_contains($support, '..') || ! self::supportedReference($file, $root.'/'.$support, $record)) {
                        $errors[] = 'unproven '.$field.': '.$key;
                    }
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
                $promoted = $record['promoted_from'] ?? null;
                $parts = explode('/', (string) ($record['manifest_symbol'] ?? ''));
                $method = $parts[4] ?? null;
                $normalizedBase = sdNormalizePhpApiManifest($base[$record['package']] ?? []);
                $normalizedCandidate = sdNormalizePhpApiManifest($candidate[$record['package']] ?? []);
                $validPromotion = is_string($promoted)
                    && $method !== null
                    && isset($normalizedBase['types'][$promoted])
                    && ! isset($normalizedCandidate['types'][$promoted])
                    && sdPublicCategory($promoted, $normalizedBase['types'][$promoted]) === $addition['category']
                    && array_key_exists($method, $normalizedBase['types'][$promoted]['methods'] ?? []);

                if (! $validPromotion) {
                    $errors[] = 'required Implement method is breaking: '.$key;
                }
            }
        }
        foreach (array_diff_key($expected, $seen) as $key => $_) {
            $errors[] = 'missing record: '.$key;
        }
        sort($errors);

        return $errors;
    }
}
