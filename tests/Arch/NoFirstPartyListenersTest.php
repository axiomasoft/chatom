<?php

declare(strict_types=1);

/** @return list<string> */
function firstPartyListenerViolations(string $root): array
{
    $violations = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        foreach (file($file->getPathname()) ?: [] as $index => $line) {
            if (preg_match('/(?:Event::(?:listen|subscribe)|\$events->listen)\s*\(/', $line) === 1) {
                $violations[] = $file->getPathname().':'.($index + 1);
            }
        }
    }

    sort($violations);

    return $violations;
}

it('has no first party event listeners in package sources', function (): void {
    $violations = [];

    foreach ([...glob(dirname(__DIR__, 2).'/packages/*/src') ?: [], ...glob(dirname(__DIR__, 2).'/packages/core/modules/*/src') ?: []] as $root) {
        $violations = [...$violations, ...firstPartyListenerViolations($root)];
    }

    expect($violations)->toBe([]);
});

it('detects the listener fixture at its exact line', function (): void {
    $path = __DIR__.'/fixtures/listeners/Violation.php';

    expect(firstPartyListenerViolations(dirname($path)))->toBe([$path.':9']);
});
