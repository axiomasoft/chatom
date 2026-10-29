<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Architecture;

use ChatomTooling\Quality\ZoneMap;
use DOMDocument;
use DOMXPath;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/** Structural ownership checks; the root reasons describe why composition coverage is retained. */
final class TestPlacement
{
    /** @return list<string> */
    public static function errors(string $root, ZoneMap $map, array $reasons, array $configs = []): array
    {
        $errors = [];
        foreach (glob($root.'/packages/*/composer.json') ?: [] as $manifest) {
            $package = basename(dirname($manifest));
            $base = realpath(dirname($manifest).'/tests');
            $xml = $configs[$package] ?? @file_get_contents(dirname($manifest).'/phpunit.xml');
            $document = new DOMDocument;

            if ($base === false || ! is_string($xml) || ! $document->loadXML($xml)) {
                $errors[] = $package.': missing own suite';

                continue;
            }
            $files = [];
            foreach ((new DOMXPath($document))->query('/phpunit/testsuites/testsuite/*[self::directory or self::file]') as $node) {
                $path = realpath(dirname($manifest).'/'.trim($node->textContent));

                if ($path === false || ($path !== $base && ! str_starts_with($path, $base.'/'))) {
                    $errors[] = $package.': suite escapes own tests: '.trim($node->textContent);

                    continue;
                }
                $files = [...$files, ...self::testFiles($path)];
            }

            if ($files === []) {
                $errors[] = $package.': empty own suite';
            }
        }

        $used = [];
        foreach (self::testFiles($root.'/tests') as $file) {
            $relative = substr($file, strlen($root) + 1);
            $zone = $map->zoneOfTest($relative);

            if ($zone === null || trim($reasons[$zone] ?? '') === '') {
                $errors[] = $relative.': missing root composition reason';
            } else {
                $used[$zone] = true;
            }
        }
        foreach ($reasons as $zone => $reason) {
            if (! isset($used[$zone])) {
                $errors[] = $zone.': unused root composition reason';
            }
        }

        return $errors;
    }

    /** @return list<string> */
    private static function testFiles(string $path): array
    {
        if (is_file($path)) {
            return str_ends_with($path, 'Test.php') ? [$path] : [];
        }
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && str_ends_with($file->getPathname(), 'Test.php')
                && ! str_contains($file->getPathname(), '/Fixtures/') && ! str_contains($file->getPathname(), '/Support/')) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }
}
