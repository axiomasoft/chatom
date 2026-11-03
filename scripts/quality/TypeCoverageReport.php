<?php

declare(strict_types=1);

namespace ChatomTooling\Quality;

use Pest\TypeCoverage\Support\ConfigurationSourceDetector;
use RuntimeException;
use Symfony\Component\Finder\Finder;
use Throwable;

final class TypeCoverageReport
{
    /** @return list<string> */
    public static function selectedFiles(string $root): array
    {
        $root = realpath($root) ?: throw new RuntimeException('Type coverage source root is missing.');
        $source = ConfigurationSourceDetector::detect(['--configuration='.$root.'/phpunit.xml']);
        // Match the installed plugin selection, including its literal trait-content filter.
        $files = Finder::create()->in($source)->name('*.php')->notName('*.blade.php')->files();
        $files = array_filter(iterator_to_array($files), static fn (string $file): bool => ! str_contains(file_get_contents($file), 'trait '));
        $paths = array_map(static fn (string $file): string => str_replace($root.DIRECTORY_SEPARATOR, '', $file), array_keys($files));
        sort($paths);

        return $paths;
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
