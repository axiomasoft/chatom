<?php

declare(strict_types=1);

use Chatom\Tests\Arch\Support\GlossaryScanner;
use Illuminate\Filesystem\Filesystem;

function glossaryGateData(): array
{
    return json_decode((string) file_get_contents(__DIR__.'/glossary-forbidden.json'), true, 512, JSON_THROW_ON_ERROR);
}

test('retired glossary names do not appear in code, contracts, clients or docs', function (): void {
    expect(GlossaryScanner::scan(getenv('CHATOM_GLOSSARY_ROOT') ?: dirname(__DIR__, 2), glossaryGateData()))->toBe([]);
});

test('the archived P5.1 review patch exclusion leaves current files scanned', function (): void {
    $root = sys_get_temp_dir().'/chatom-evidence-glossary-'.bin2hex(random_bytes(6));
    $archive = 'artifacts/architecture/p5-1/candidate.diff';
    $current = [
        'artifacts/architecture/p5-1/current.md',
        'artifacts/architecture/p5-1/candidate.diff.unreviewed',
        'packages/core/src/Current.php',
        'packages/core/resources/contracts/current.json',
        'clients/current.ts',
        'docs/reference/current.md',
        'tests/Fixtures/Architecture/security-matrix.json',
    ];
    $term = 'actor'.' ID';

    try {
        foreach ([$archive, ...$current] as $path) {
            $file = $root.'/'.$path;
            (new Filesystem)->ensureDirectoryExists(dirname($file), 0700);
            file_put_contents($file, $term);
        }
        $expected = array_map(static fn (string $path): string => $path.':1 G13 '.$term.' (use actor-ref)', $current);
        sort($expected);

        expect(GlossaryScanner::scan($root, glossaryGateData()))->toBe($expected)
            ->and(file_get_contents($root.'/'.$archive))->toBe($term);
    } finally {
        (new Filesystem)->deleteDirectory($root);
    }
});

test('glossary mutation: retired names in a fixture are reported', function (): void {
    expect(GlossaryScanner::scan(__DIR__.'/fixtures/glossary', glossaryGateData()))
        ->toBe([
            'Violation.php:7 A01 Chat'.'able (use Actor)',
            'Violation.php:9 G07 Pan'.'elRegistry (use SpaceRegistry)',
            'Violation.php:9 S02 Pan'.'el (use Space)',
        ]);

    $data = glossaryGateData();
    $entry = $data['preserve'][0];
    $root = sys_get_temp_dir().'/chatom-glossary-'.bin2hex(random_bytes(8));
    $file = $root.'/'.$entry['path'];
    mkdir(dirname($file), 0700, true);

    try {
        file_put_contents($file, $entry['contains']);
        expect(GlossaryScanner::scan($root, $data))->toBe([]);
        file_put_contents($file, $entry['contains'].' '.$entry['term']);
        $hits = GlossaryScanner::scan($root, $data);
        expect($hits)->toHaveCount(1)
            ->and($hits[0])->toContain(' '.$entry['rule'].' '.$entry['term'].' ');
        file_put_contents($file, $entry['contains'].' Pan'.'elRegistry');
        expect(GlossaryScanner::scan($root, $data))->toHaveCount(2);
        file_put_contents($file, "\0".'Pan'.'elRegistry');
        expect(GlossaryScanner::scan($root, $data))->toBe([]);
        file_put_contents($file, 'Pan'.'elRegistry');
        $excluded = $root.'/vendor';
        rename(dirname($file), $excluded);
        expect(GlossaryScanner::scan($root, $data))->toBe([]);
        rename($excluded, dirname($file));
    } finally {
        unlink($file);
        rmdir(dirname($file));
        rmdir(dirname($file, 2));
        rmdir($root);
    }
});

test('parity evidence preserves only reviewed text at its reviewed path', function (): void {
    $data = glossaryGateData();
    $entries = array_values(array_filter($data['preserve'], static fn (array $entry): bool => str_starts_with($entry['path'], 'tests/Fixtures/Quality/old-parity/')
        || $entry['path'] === 'artifacts/P6.3/old-parity.json',
    ));
    expect($entries)->not->toBeEmpty();

    foreach ($entries as $entry) {
        $root = sys_get_temp_dir().'/chatom-parity-glossary-'.bin2hex(random_bytes(6));
        $file = $root.'/'.$entry['path'];
        mkdir(dirname($file), 0700, true);

        try {
            file_put_contents($file, $entry['contains']);
            expect(GlossaryScanner::scan($root, $data))->toBe([]);

            // A new occurrence outside the approved snippet must still be reported.
            file_put_contents($file, $entry['contains'].' '.$entry['term']);
            expect(GlossaryScanner::scan($root, $data))->toHaveCount(1);

            // The preserved term cannot shelter a different forbidden name on the same line.
            file_put_contents($file, $entry['contains'].' Chat'.'able');
            $hits = GlossaryScanner::scan($root, $data);
            expect($hits)->toHaveCount(1)
                ->and($hits[0])->toContain(' A01 ');

            // Copying a historic quote to a different path does not preserve it there.
            file_put_contents($file, $entry['contains']);
            rename($file, $file.'.unreviewed');
            expect(GlossaryScanner::scan($root, $data))->not->toBeEmpty();
        } finally {
            new Filesystem()->deleteDirectory($root);
        }
    }
});

test('serialized media-kind preservation is confined to the exact graph fixture spelling', function (): void {
    $data = glossaryGateData();
    $entries = array_values(array_filter($data['preserve'], static fn (array $entry): bool => $entry['path'] === 'tests/Fixtures/Plugins/compiled-graph.json'
        && str_ends_with($entry['contains'], '",')));
    expect($entries)->toHaveCount(1);
    $entry = $entries[0];
    $root = sys_get_temp_dir().'/chatom-graph-glossary-'.bin2hex(random_bytes(6));
    $file = $root.'/'.$entry['path'];
    mkdir(dirname($file), 0700, true);

    try {
        file_put_contents($file, $entry['contains']);
        expect(GlossaryScanner::scan($root, $data))->toBe([]);
        file_put_contents($file, $entry['contains'].' '.$entry['term']);
        expect(GlossaryScanner::scan($root, $data))->toHaveCount(1);
        file_put_contents($file, $entry['contains'].' Chat'.'able');
        expect(GlossaryScanner::scan($root, $data))->toHaveCount(1);
        file_put_contents($file, $entry['contains']);
        rename($file, $file.'.unreviewed');
        expect(GlossaryScanner::scan($root, $data))->toHaveCount(1);
    } finally {
        new Filesystem()->deleteDirectory($root);
    }
});

test('custom-prefix agent reply schema names preserve only their exact golden identifiers', function (): void {
    $data = glossaryGateData();
    $entries = array_values(array_filter($data['preserve'], static fn (array $entry): bool => $entry['rule'] === 'A02'
        && str_starts_with($entry['path'], 'tests/Golden/schema/')
        && str_starts_with($entry['term'], 'crm_chat_'.'agent_reply_')));
    expect($entries)->not->toBeEmpty();

    foreach ($entries as $entry) {
        $root = sys_get_temp_dir().'/chatom-schema-glossary-'.bin2hex(random_bytes(6));
        $file = $root.'/'.$entry['path'];
        mkdir(dirname($file), 0700, true);

        try {
            file_put_contents($file, $entry['contains']);
            expect(GlossaryScanner::scan($root, $data))->toBe([]);
            file_put_contents($file, $entry['contains'].' chat'.'_agent');
            expect(GlossaryScanner::scan($root, $data))->toHaveCount(1);
            file_put_contents($file, $entry['contains']);
            rename($file, $file.'.unreviewed');
            expect(GlossaryScanner::scan($root, $data))->toHaveCount(1);
        } finally {
            new Filesystem()->deleteDirectory($root);
        }
    }
});

test('ignored runner evidence leaves tracked artifacts and product files fully scanned', function (): void {
    $root = sys_get_temp_dir().'/chatom-evidence-scope-'.bin2hex(random_bytes(6));
    $files = new Filesystem;
    $files->ensureDirectoryExists($root.'/artifacts');
    $files->ensureDirectoryExists($root.'/packages/core/src');
    $files->ensureDirectoryExists($root.'/docs/.claude');
    $files->ensureDirectoryExists($root.'/.claude');
    $files->ensureDirectoryExists($root.'/.agents');
    file_put_contents($root.'/.gitignore', "/artifacts/private.log\n/artifacts/tracked.log\n.claude/\n.agents/\n/standalone.php\n");
    $term = 'Pan'.'elRegistry';
    foreach (['artifacts/private.log', 'artifacts/tracked.log', 'artifacts/current.md', 'packages/core/src/Current.php',
        'docs/.claude/local.json', '.claude/tracked.md', '.agents/private.md', '.agents/tracked.md', 'standalone.php'] as $path) {
        file_put_contents($root.'/'.$path, $term);
    }

    try {
        exec('git -C '.escapeshellarg($root).' init -q', $output, $exit);
        expect($exit)->toBe(0);
        exec('git -C '.escapeshellarg($root).' add -f artifacts/tracked.log .claude/tracked.md .agents/tracked.md', $output, $exit);
        expect($exit)->toBe(0);
        $hits = GlossaryScanner::scan($root, glossaryGateData());
        expect($hits)->toHaveCount(12)
            ->and(implode("\n", $hits))->toContain('artifacts/tracked.log', 'artifacts/current.md', 'packages/core/src/Current.php', '.claude/tracked.md', '.agents/tracked.md', 'standalone.php')
            ->and(implode("\n", $hits))->not->toContain('artifacts/private.log', '.agents/private.md', 'docs/.claude/local.json');
    } finally {
        $files->deleteDirectory($root);
    }
});

test('retired root namespaces do not match a distinct owner namespace suffix', function (): void {
    $root = sys_get_temp_dir().'/chatom-namespace-glossary-'.bin2hex(random_bytes(6));
    mkdir($root, 0700);
    $file = $root.'/Current.php';
    $legacy = 'Chatom\\'.'Voice\\Example';

    try {
        file_put_contents($file, 'use AgenTools\\'.$legacy.';');
        expect(GlossaryScanner::scan($root, glossaryGateData()))->toBe([]);
        file_put_contents($file, 'use '.$legacy.';');
        expect(GlossaryScanner::scan($root, glossaryGateData()))->toHaveCount(1);
        file_put_contents($file, 'use \\'.$legacy.';');
        expect(GlossaryScanner::scan($root, glossaryGateData()))->toHaveCount(1);
    } finally {
        new Filesystem()->deleteDirectory($root);
    }
});

test('AgenTools delivery values preserve only their exact owner source spellings', function (): void {
    $data = glossaryGateData();
    $entries = array_values(array_filter($data['preserve'], static fn (array $entry): bool => $entry['rule'] === 'G04'
        && str_starts_with($entry['path'], 'integrations/agentools-chatom/src/')));
    expect($entries)->toHaveCount(5);

    foreach ($entries as $entry) {
        $root = sys_get_temp_dir().'/chatom-owner-glossary-'.bin2hex(random_bytes(6));
        $file = $root.'/'.$entry['path'];
        mkdir(dirname($file), 0700, true);

        try {
            file_put_contents($file, $entry['contains']);
            expect(GlossaryScanner::scan($root, $data))->toBe([]);
            file_put_contents($file, $entry['contains'].' '.$entry['term']);
            expect(GlossaryScanner::scan($root, $data))->toHaveCount(1);
            file_put_contents($file, $entry['contains']);
            rename($file, $file.'.unreviewed');
            expect(GlossaryScanner::scan($root, $data))->not->toBeEmpty();
        } finally {
            new Filesystem()->deleteDirectory($root);
        }
    }
});
