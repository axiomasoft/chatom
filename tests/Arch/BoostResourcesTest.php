<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2).'/scripts/docs-claim-gate.php';

it('ships Boost guidelines and skills that name only real symbols and commands', function (): void {
    $root = dirname(__DIR__, 2);
    $files = [
        ...glob($root.'/packages/*/resources/boost/guidelines/*.blade.php') ?: [],
        ...glob($root.'/packages/*/resources/boost/skills/*/SKILL.md') ?: [],
    ];
    expect($files)->not->toBeEmpty();

    $commands = [];
    foreach (glob($root.'/packages/*/src', GLOB_ONLYDIR) ?: [] as $src) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS)) as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), 'Command.php')) {
                continue;
            }
            if (preg_match('/\$signature\s*=\s*[\'"](chatom:[a-z0-9:-]+)/', (string) file_get_contents($file->getPathname()), $m) === 1) {
                $commands[] = $m[1];
            }
        }
    }

    foreach ($files as $file) {
        $text = (string) file_get_contents($file);

        if (str_ends_with($file, 'SKILL.md')) {
            expect(preg_match('/\A---\nname: ([a-z0-9-]+)\ndescription: (.+)\n---\n/', $text, $front))->toBe(1, $file)
                ->and($front[1])->toBe(basename(dirname($file)))
                ->and(strlen($front[2]))->toBeLessThanOrEqual(1024);
        }

        preg_match_all('/(?<![\\\\\w])\\\\?(Chatom(?:\\\\{1,2}[A-Z][A-Za-z0-9_]*)+)/', $text, $s);
        foreach (array_unique($s[1]) as $raw) {
            expect(chatomDocsSymbolResolves($root, str_replace('\\\\', '\\', $raw)))->toBeTrue("{$raw} in {$file}");
        }

        preg_match_all('/\bchatom:[a-z0-9:-]+/', $text, $c);
        foreach (array_unique($c[0]) as $command) {
            expect($commands)->toContain($command);
        }
    }

    foreach (glob($root.'/packages/*/.gitattributes') ?: [] as $attributes) {
        expect((string) file_get_contents($attributes))->not->toMatch('#^/resources\s+export-ignore#m');
    }
});

it('ships the expected skills in core and testkit', function (): void {
    $root = dirname(__DIR__, 2);

    foreach ([
        'packages/core/resources/boost/guidelines/core.blade.php',
        'packages/core/resources/boost/skills/chatom-development/SKILL.md',
        'packages/core/resources/boost/skills/chatom-plugin-development/SKILL.md',
        'packages/testkit/resources/boost/skills/chatom-plugin-testing/SKILL.md',
    ] as $path) {
        expect(is_file($root.'/'.$path))->toBeTrue($path);
    }
});
