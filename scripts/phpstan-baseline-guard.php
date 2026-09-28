<?php

declare(strict_types=1);

use Nette\Neon\Neon;

require dirname(__DIR__).'/vendor/autoload.php';

/** @return array<string, int> */
function loadBaseline(string $neon): array
{
    if (trim($neon) === '') {
        return [];
    }

    $decoded = Neon::decode($neon);

    if (! is_array($decoded) || ! is_array($decoded['parameters']['ignoreErrors'] ?? null)) {
        throw new RuntimeException('Invalid baseline: expected parameters.ignoreErrors entries');
    }

    $entries = $decoded['parameters']['ignoreErrors'];
    $keys = [];

    foreach ($entries as $entry) {
        if (! is_array($entry)
            || ! is_string($entry['path'] ?? null)
            || ! is_string($entry['message'] ?? $entry['rawMessage'] ?? null)
            || ! is_int($entry['count'] ?? 1)
            || ($entry['count'] ?? 1) < 0
            || (isset($entry['identifier']) && ! is_string($entry['identifier']))) {
            throw new RuntimeException('Invalid baseline entry');
        }

        $message = $entry['message'] ?? $entry['rawMessage'] ?? '';
        $key = ($entry['path'] ?? '-')."\t".($entry['identifier'] ?? '-')."\t".$message;
        $keys[$key] = ($keys[$key] ?? 0) + (int) ($entry['count'] ?? 1);
    }

    ksort($keys);

    return $keys;
}

/**
 * @param  array<string, int>  $base
 * @param  array<string, int>  $head
 * @return list<string>
 */
function diff(array $base, array $head): array
{
    $violations = [];

    foreach ($head as $key => $count) {
        $before = $base[$key] ?? 0;

        if ($count > $before) {
            $violations[] = sprintf('+%d %s', $count - $before, str_replace("\t", ' ', $key));
        }
    }

    return $violations;
}

function readBaselineFile(string $path): string
{
    if (! is_file($path) || ! is_readable($path)) {
        throw new RuntimeException('Cannot read baseline: '.$path);
    }

    $contents = file_get_contents($path);

    if ($contents === false) {
        throw new RuntimeException('Cannot read baseline: '.$path);
    }

    return $contents;
}

/** Baseline spelling changes can be supplied with --renames=<json>. */
function main(): int
{
    $root = dirname(__DIR__);
    $options = getopt('', ['base:', 'baseline:', 'baseline-base-file:', 'renames::']);
    $baselinePath = $options['baseline'] ?? 'phpstan-baseline.neon';
    $headPath = str_starts_with($baselinePath, '/') ? $baselinePath : $root.'/'.$baselinePath;
    $head = loadBaseline(readBaselineFile($headPath));

    if (isset($options['baseline-base-file'])) {
        $baseNeon = readBaselineFile($options['baseline-base-file']);
    } else {
        $git = 'git -C '.escapeshellarg($root);
        $mergeBase = trim((string) shell_exec($git.' merge-base HEAD origin/main 2>/dev/null'));
        $ref = $options['base'] ?? ($mergeBase !== '' ? $mergeBase : 'main');
        exec($git.' rev-parse --verify '.escapeshellarg($ref.'^{commit}').' 2>/dev/null', $output, $status);

        if ($status !== 0) {
            throw new RuntimeException('Cannot resolve baseline base ref: '.$ref);
        }

        $baseNeon = (string) shell_exec($git.' show '.escapeshellarg($ref.':'.$baselinePath).' 2>/dev/null');
    }

    $base = loadBaseline($baseNeon);
    // Moves/renames (PLAN2 P03) change key spelling, not the error set: translate base keys first.
    $renamesPath = $root.'/'.($options['renames'] ?? 'phpstan-baseline-renames.json');

    if (is_file($renamesPath)) {
        $renames = json_decode((string) file_get_contents($renamesPath), true, 512, JSON_THROW_ON_ERROR);
        $translated = [];
        foreach ($base as $key => $count) {
            $new = $renames[$key] ?? $key;
            $translated[$new] = ($translated[$new] ?? 0) + $count;
        }
        $base = $translated;
    }
    $violations = diff($base, $head);

    if ($violations !== []) {
        fwrite(STDERR, "PHPStan baseline grew (baseline may only shrink):\n".implode("\n", $violations)."\n");

        return 1;
    }

    fwrite(STDOUT, sprintf("OK baseline entries=%d (base=%d)\n", count($head), count($base)));

    return 0;
}

try {
    exit(main());
} catch (Throwable $error) {
    fwrite(STDERR, 'Baseline guard refused: '.$error->getMessage().PHP_EOL);
    exit(1);
}
