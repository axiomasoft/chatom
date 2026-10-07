<?php

declare(strict_types=1);

namespace Chatom\Bench\Direct;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/** Reads the per-worker NDJSON sample files a run leaves behind. */
final class SampleReader
{
    /** @return list<array{op: string, ms: float, ok: bool}> */
    public static function readDir(string $directory): array
    {
        $samples = [];

        foreach (self::files($directory) as $file) {
            $handle = fopen($file, 'rb');

            if ($handle === false) {
                throw new RuntimeException("Cannot read [{$file}].");
            }

            while (($line = fgets($handle)) !== false) {
                $line = trim($line);

                if ($line === '') {
                    continue;
                }

                /** @var array{op: string, ms: float|int, ok: bool} $sample */
                $sample = json_decode($line, true, 8, JSON_THROW_ON_ERROR);
                $samples[] = ['op' => $sample['op'], 'ms' => (float) $sample['ms'], 'ok' => $sample['ok']];
            }

            fclose($handle);
        }

        return $samples;
    }

    /** Digest of the raw samples: sha256 over the sorted per-file digests. */
    public static function digest(string $directory): string
    {
        $parts = [];

        foreach (self::files($directory, recursive: true) as $file) {
            $parts[] = substr($file, strlen(rtrim($directory, '/'))).':'.hash_file('sha256', $file);
        }

        return hash('sha256', implode("\n", $parts));
    }

    /** @return list<string> */
    private static function files(string $directory, bool $recursive = false): array
    {
        if (! $recursive) {
            $files = (($matches = glob(rtrim($directory, '/').'/w*.ndjson')) !== false ? $matches : []);
            sort($files);

            return $files;
        }

        $files = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && str_ends_with($file->getFilename(), '.ndjson')) {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }
}
