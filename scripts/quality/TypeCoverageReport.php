<?php

declare(strict_types=1);

namespace ChatomTooling\Quality;

use Pest\TypeCoverage\Support\ConfigurationSourceDetector;
use PhpToken;
use RuntimeException;
use Symfony\Component\Finder\Finder;
use Throwable;

final class TypeCoverageReport
{
    /** @return list<string> */
    public static function selectedFiles(string $root): array
    {
        $root = realpath($root) ?: throw new RuntimeException('Type coverage source root is missing.');
        $source = ConfigurationSourceDetector::detect(['--configuration', $root.'/phpunit.xml']);
        $files = [];
        foreach ($source as $entry) {
            if (is_dir($entry)) {
                foreach (Finder::create()->in($entry)->name('*.php')->notName('*.blade.php')->files() as $file) {
                    $files[] = $file->getPathname();
                }
            } elseif (is_file($entry) && str_ends_with($entry, '.php') && ! str_ends_with($entry, '.blade.php')) {
                $files[] = $entry;
            }
        }
        // Match the installed plugin selection, including its token-based trait declaration filter.
        $files = array_filter($files, static fn (string $file): bool => ! self::declaresTrait((string) file_get_contents($file)));
        $paths = array_map(static fn (string $file): string => str_replace($root.DIRECTORY_SEPARATOR, '', $file), $files);
        $paths = array_values(array_unique($paths));
        sort($paths);

        return $paths;
    }

    private static function declaresTrait(string $code): bool
    {
        if (stripos($code, 'trait') === false) {
            return false;
        }

        $afterTrait = false;
        foreach (PhpToken::tokenize($code) as $token) {
            if ($token->isIgnorable()) {
                continue;
            }

            if ($afterTrait && $token->is(T_STRING)) {
                return true;
            }

            $afterTrait = $token->is(T_TRAIT);
        }

        return false;
    }

    public static function check(string $root, string $reportPath): int
    {
        if (! is_file($reportPath)) {
            throw new RuntimeException('Type coverage report is missing.');
        }
        $report = json_decode(file_get_contents($reportPath), true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($report) || ($report['format'] ?? null) !== 'pest'
            || ! is_array($report['result'] ?? null) || ! array_is_list($report['result'])) {
            throw new RuntimeException('Malformed type coverage report.');
        }
        $expected = array_fill_keys(self::selectedFiles($root), true);

        if ($expected === []) {
            throw new RuntimeException('Type coverage selected no source files.');
        }
        $seen = [];
        foreach ($report['result'] as $row) {
            if (! is_array($row) || ! is_string($row['file'] ?? null)
                || (! is_int($row['percentage'] ?? null) && ! is_float($row['percentage'] ?? null))
                || $row['percentage'] < 0 || $row['percentage'] > 100) {
                throw new RuntimeException('Malformed type coverage result row.');
            }
            $file = $row['file'];

            if (isset($seen[$file])) {
                throw new RuntimeException('Type coverage duplicate file: '.$file);
            }

            if (! isset($expected[$file])) {
                throw new RuntimeException('Type coverage unexpected file: '.$file);
            }
            $seen[$file] = true;
        }
        $missing = array_keys(array_diff_key($expected, $seen));

        if ($missing !== []) {
            throw new RuntimeException('Type coverage missing '.count($missing).' source files: '.implode(', ', $missing));
        }

        return count($seen);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    require dirname(__DIR__, 2).'/vendor/autoload.php';

    try {
        $report = $argv[1] ?? throw new RuntimeException('Usage: TypeCoverageReport.php <report.json>');
        $count = TypeCoverageReport::check(dirname(__DIR__, 2), $report);
        fwrite(STDOUT, 'OK complete type coverage report: '.$count.' source files'.PHP_EOL);
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage().PHP_EOL);
        exit(1);
    }
}
