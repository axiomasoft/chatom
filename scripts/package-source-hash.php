<?php

declare(strict_types=1);

/**
 * Hash package paths and contents, independent of filesystem timestamps and zip metadata.
 */
function chatomPackageSourceHash(string $directory): string
{
    $files = [];
    $root = rtrim($directory, '/').'/';
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    );

    foreach ($iterator as $file) {
        if (! $file instanceof SplFileInfo || ! $file->isFile()) {
            continue;
        }

        $relative = substr($file->getPathname(), strlen($root));

        if (preg_match('~(^|/)(?:\.git|\.phpunit\.cache|vendor|node_modules)/~', $relative) === 1) {
            continue;
        }

        $files[$relative] = hash_file('sha256', $file->getPathname());
    }

    ksort($files);

    return hash('sha256', json_encode($files, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
}
