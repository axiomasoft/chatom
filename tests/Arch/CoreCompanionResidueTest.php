<?php

declare(strict_types=1);
use Symfony\Component\Process\Process;

/** @return list<string> */
function coreCompanionResidueProblems(string $root, string $manifest, ?string $base = null): array
{
    $data = json_decode((string) file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
    $problems = [];
    expect($data['schema'])->toBe('chatom-core-residue/v1');
    $entries = $data['entries'];
    $counts = array_fill(0, count($entries), 0);
    $keys = [];
    foreach ($entries as $entry) {
        expect($entry['max'])->toBeInt()->toBeGreaterThan(0);
        expect($entry['owner'])->toMatch('/^(?:PLAN3\.)?P(?:04\.3|08\.[123]|10\.1)$/');
        expect($entry['path'])->toStartWith('packages/core/src/')->toEndWith('.php');
        $key = $entry['path']."\n".$entry['pattern'];
        expect($keys)->not->toContain($key);
        $keys[] = $key;
    }
    $source = $root.'/packages/core/src';
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $path = substr($file->getPathname(), strlen($root) + 1);
        foreach (file($file->getPathname(), FILE_IGNORE_NEW_LINES) ?: [] as $number => $line) {
            if (preg_match('/attachment|webhook/i', $line) !== 1) {
                continue;
            }
            $matched = false;
            foreach ($entries as $index => $entry) {
                if ($entry['path'] === $path && preg_match($entry['pattern'], trim($line)) === 1) {
                    $counts[$index]++;
                    $matched = true;
                }
            }

            if (! $matched) {
                $problems[] = 'unlisted residue: '.$path.':'.($number + 1).' '.trim($line);
            }
        }
    }
    foreach ($entries as $index => $entry) {
        if ($counts[$index] === 0 || $counts[$index] > $entry['max']) {
            $problems[] = 'residue count: '.$entry['path'].' actual='.$counts[$index].' max='.$entry['max'];
        }
    }

    if ($base !== null) {
        $previous = json_decode($base, true, flags: JSON_THROW_ON_ERROR);
        $limits = [];
        foreach ($previous['entries'] as $entry) {
            $limits[$entry['path']."\n".$entry['pattern']] = $entry['max'];
        }
        foreach ($entries as $entry) {
            $key = $entry['path']."\n".$entry['pattern'];

            if (! isset($limits[$key]) || $entry['max'] > $limits[$key]) {
                $problems[] = 'residue inventory growth: '.$entry['path'];
            }
        }
    }

    return $problems;
}

test('core companion residue matches the shrink-only inventory', function (): void {
    $root = getenv('CHATOM_CORE_RESIDUE_ROOT') ?: dirname(__DIR__, 2);
    $manifest = getenv('CHATOM_CORE_RESIDUE_MANIFEST') ?: __DIR__.'/core-companion-residue.json';
    $basePath = getenv('CHATOM_CORE_RESIDUE_BASE_PATH');
    $base = is_string($basePath) && $basePath !== '' ? (string) file_get_contents($basePath) : null;

    if ($base === null) {
        foreach (['HEAD', 'HEAD^'] as $revision) {
            $result = new Process(['git', 'show', $revision.':tests/Arch/core-companion-residue.json'], dirname(__DIR__, 2));
            $result->run();

            if ($result->isSuccessful()) {
                $previous = json_decode($result->getOutput(), true, flags: JSON_THROW_ON_ERROR);
                // A Git-proven relocation preserves residue identity and its original limit.
                $renames = new Process(['git', 'diff', '--name-status', '-z', '-M', $revision, '--', 'packages/core/src'], dirname(__DIR__, 2));
                $renames->mustRun();
                $fields = explode("\0", rtrim($renames->getOutput(), "\0"));
                $paths = [];
                for ($index = 0; $index < count($fields);) {
                    $status = $fields[$index++];
                    $from = $fields[$index++] ?? '';

                    if (str_starts_with($status, 'R') || str_starts_with($status, 'C')) {
                        $to = $fields[$index++] ?? '';

                        if (str_starts_with($status, 'R')) {
                            $paths[$from] = $to;
                        }
                    }
                }
                foreach ($previous['entries'] as &$entry) {
                    $entry['path'] = $paths[$entry['path']] ?? $entry['path'];
                }
                unset($entry);
                expect(coreCompanionResidueProblems($root, $manifest, json_encode($previous, JSON_THROW_ON_ERROR)))->toBe([]);
            }
        }
    }
    expect(coreCompanionResidueProblems($root, $manifest, $base))->toBe([]);
});
