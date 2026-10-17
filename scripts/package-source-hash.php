<?php

declare(strict_types=1);

/**
 * Hash package paths and contents, independent of filesystem timestamps and zip metadata.
 *
 * The files are the ones git tracks plus new, not ignored ones — the set the archive builder stages
 * (scripts/consumer-archive.sh) — so a build product ignored by git (dist/, var/, composer.lock, caches) cannot make a
 * working tree hash differently from a fresh checkout of the same commit.
 */
function chatomPackageSourceHash(string $directory): string
{
    $root = rtrim($directory, '/').'/';
    $process = proc_open(['git', '-C', $root, 'ls-files', '-co', '--exclude-standard', '-z'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

    if (! is_resource($process)) {
        throw new RuntimeException('Unable to start git to list the package files.');
    }
    $listing = (string) stream_get_contents($pipes[1]);
    $error = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    if (proc_close($process) !== 0) {
        throw new RuntimeException('git ls-files failed for '.$root.': '.trim($error));
    }

    $files = [];

    foreach (explode("\0", $listing) as $relative) {
        // A tracked file deleted in the working tree is still listed by git: hash what exists.
        if ($relative === '' || ! is_file($root.$relative) || preg_match('~(^|/)(?:\.git|\.phpunit\.cache|vendor|node_modules)/~', $relative) === 1) {
            continue;
        }

        $files[$relative] = hash_file('sha256', $root.$relative);
    }

    ksort($files);

    return hash('sha256', json_encode($files, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
}
